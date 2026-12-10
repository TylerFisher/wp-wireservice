<?php
declare(strict_types=1);
/**
 * AT Protocol OAuth client: connect, token refresh, and disconnect.
 *
 * The site is a confidential OAuth client. Its client_id is the URL of the
 * client metadata document it serves (see Endpoints\ClientMetadataController),
 * and it talks to the account's own authorization server with PAR, PKCE,
 * DPoP, and private_key_jwt client authentication.
 *
 * @package Wireservice
 */

namespace Wireservice;

if (! defined('ABSPATH')) {
  exit;
}

use Jose\Component\KeyManagement\JWKFactory;

class ConnectionsManager
{
  public const OPTION = "wireservice_connection";

  /**
   * Outcome of recent token renewals, read by Site Health.
   */
  public const STATUS_OPTION = "wireservice_refresh_status";

  private const LOCK_OPTION = "wireservice_refresh_lock";
  private const FLOW_TRANSIENT = "wireservice_oauth_flow";

  /**
   * Seconds a refresh may hold the lock. Covers two token requests of
   * REFRESH_TIMEOUT each (the DPoP nonce retry) plus margin.
   */
  private const LOCK_TTL = 90;
  private const REFRESH_TIMEOUT = 30;

  public const SCOPES = "atproto repo:site.standard.publication repo:site.standard.document blob:*/*";

  /**
   * Auth server errors that reject the client registration rather than the
   * session. Reconnecting does not fix these, so the session is kept.
   */
  public const CLIENT_CONFIG_ERRORS = ["invalid_client", "invalid_client_metadata", "unauthorized_client"];

  /**
   * Expiry this process wrote into the lock row, so it releases only its own lock.
   */
  private string $lock_value = "";

  /**
   * Initialize the connections manager.
   *
   * @return void
   */
  public function init(): void
  {
    add_action("admin_post_wireservice_connect", [$this, "handle_connect"]);
    add_action("admin_post_wireservice_disconnect", [$this, "handle_disconnect"]);
    add_action("admin_init", [$this, "handle_oauth_callback"]);
  }

  /**
   * The client_id: the URL of this site's client metadata document.
   *
   * Always https, so cron and CLI requests produce the same value as the browser.
   *
   * @return string
   */
  public static function client_id(): string
  {
    return set_url_scheme(rest_url("wireservice/v1/client-metadata"), "https");
  }

  /**
   * The OAuth redirect URI.
   *
   * @return string
   */
  public static function redirect_uri(): string
  {
    return admin_url("options-general.php?page=wireservice", "https");
  }

  /**
   * Resolve the handle, push the authorization request, and return the URL to send the browser to.
   *
   * @param string $handle Handle or DID of the account to connect.
   * @return string|\WP_Error
   */
  public function start_authorization(string $handle)
  {
    $resolved = Resolver::resolve($handle);
    if (is_wp_error($resolved)) {
      return $resolved;
    }

    $auth_server = $resolved["auth_server"];
    $verifier = self::base64url(random_bytes(32));
    $state = wp_generate_password(40, false);
    $dpop_jwk = JWKFactory::createECKey("P-256")->all();

    set_transient(self::FLOW_TRANSIENT, [
      "state" => $state,
      "verifier" => $verifier,
      "dpop_jwk" => Encryption::encrypt((string) wp_json_encode($dpop_jwk)),
      "did" => $resolved["did"],
      "handle" => $resolved["handle"],
      "pds_endpoint" => $resolved["pds_endpoint"],
      "auth_server" => $auth_server,
    ], HOUR_IN_SECONDS);

    $result = $this->auth_post($auth_server["pushed_authorization_request_endpoint"], [
      "client_id" => self::client_id(),
      "redirect_uri" => self::redirect_uri(),
      "response_type" => "code",
      "scope" => self::SCOPES,
      "state" => $state,
      "code_challenge" => self::base64url(hash("sha256", $verifier, true)),
      "code_challenge_method" => "S256",
      "login_hint" => $resolved["handle"],
    ], $dpop_jwk, $auth_server["issuer"]);

    if (is_wp_error($result)) {
      return $result;
    }
    if (empty($result["data"]["request_uri"])) {
      return self::server_error($result, __("The authorization server rejected the sign-in request.", "wireservice"));
    }

    return $auth_server["authorization_endpoint"] . "?" . http_build_query([
      "client_id" => self::client_id(),
      "request_uri" => $result["data"]["request_uri"],
    ]);
  }

  /**
   * Handle the Connect form: start authorization and leave for the auth server.
   *
   * @return void
   */
  public function handle_connect(): void
  {
    if (!current_user_can("manage_options")) {
      wp_die(esc_html__("You do not have permission to do this.", "wireservice"));
    }
    check_admin_referer("wireservice_connect", "wireservice_connect_nonce");

    $handle = sanitize_text_field(wp_unslash($_POST["handle"] ?? ""));
    $url = $handle === ""
      ? new \WP_Error("wireservice_no_handle", __("Enter your handle to connect.", "wireservice"))
      : $this->start_authorization($handle);

    if (is_wp_error($url)) {
      add_settings_error("wireservice", $url->get_error_code(), $url->get_error_message(), "error");
      set_transient("settings_errors", get_settings_errors(), 30);
      wp_safe_redirect(admin_url("options-general.php?page=wireservice&settings-updated=true"));
      exit();
    }

    // The authorization endpoint is on another host, so wp_safe_redirect() would refuse it.
    wp_redirect($url); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
    exit();
  }

  /**
   * Handle the browser's return from the authorization server.
   *
   * @return void
   */
  public function handle_oauth_callback(): void
  {
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- OAuth state is the CSRF check.
    if (($_GET["page"] ?? "") !== "wireservice" || !isset($_GET["state"])) {
      return;
    }
    if (!isset($_GET["code"]) && !isset($_GET["error"])) {
      return;
    }
    if (!current_user_can("manage_options")) {
      return;
    }

    $param = static fn(string $name): string => sanitize_text_field(wp_unslash($_GET[$name] ?? ""));

    $result = isset($_GET["error"])
      ? new \WP_Error("wireservice_denied", $param("error_description") ?: $param("error"))
      : $this->finish_authorization($param("code"), $param("state"), $param("iss"));
    // phpcs:enable

    if (is_wp_error($result)) {
      delete_transient(self::FLOW_TRANSIENT);
      add_settings_error("wireservice", $result->get_error_code(), $result->get_error_message(), "error");
      return;
    }

    wp_safe_redirect(admin_url("options-general.php?page=wireservice&connected=1"));
    exit();
  }

  /**
   * Verify the callback and exchange the code for tokens.
   *
   * @param string $code  Authorization code.
   * @param string $state State from the callback.
   * @param string $iss   Issuer from the callback (RFC 9207).
   * @return true|\WP_Error
   */
  private function finish_authorization(string $code, string $state, string $iss)
  {
    $flow = get_transient(self::FLOW_TRANSIENT);
    if (!is_array($flow) || !hash_equals($flow["state"], $state)) {
      return new \WP_Error("wireservice_state", __("Your sign-in expired or did not match. Please connect again.", "wireservice"));
    }
    delete_transient(self::FLOW_TRANSIENT);

    $auth_server = $flow["auth_server"];
    if (!hash_equals($auth_server["issuer"], $iss)) {
      return new \WP_Error("wireservice_issuer", __("The sign-in came back from an unexpected server. Please connect again.", "wireservice"));
    }

    $dpop_jwk = json_decode((string) Encryption::decrypt($flow["dpop_jwk"]), true);
    if (!is_array($dpop_jwk)) {
      return new \WP_Error("wireservice_state", __("Your sign-in expired or did not match. Please connect again.", "wireservice"));
    }

    $result = $this->auth_post($auth_server["token_endpoint"], [
      "grant_type" => "authorization_code",
      "code" => $code,
      "client_id" => self::client_id(),
      "redirect_uri" => self::redirect_uri(),
      "code_verifier" => $flow["verifier"],
    ], $dpop_jwk, $auth_server["issuer"]);

    if (is_wp_error($result)) {
      return $result;
    }
    $data = $result["data"];
    if (empty($data["access_token"]) || !is_string($data["access_token"])) {
      return self::server_error($result, __("The authorization server did not issue a token.", "wireservice"));
    }

    // The tokens must belong to the account that was resolved, not whichever account signed in.
    if (($data["sub"] ?? "") !== $flow["did"]) {
      $this->revoke($auth_server["revocation_endpoint"] ?? "", $data["refresh_token"] ?? "", $dpop_jwk, $auth_server["issuer"]);
      return new \WP_Error(
        "wireservice_account_mismatch",
        /* translators: %s: the handle entered to connect */
        sprintf(__("You signed in with a different account than @%s. Sign in as that account, or enter the handle of the account you used.", "wireservice"), $flow["handle"]),
      );
    }

    update_option(self::OPTION, [
      "did" => $flow["did"],
      "handle" => $flow["handle"],
      "pds_endpoint" => $flow["pds_endpoint"],
      "issuer" => $auth_server["issuer"],
      "token_endpoint" => $auth_server["token_endpoint"],
      "revocation_endpoint" => $auth_server["revocation_endpoint"] ?? "",
      "client_id" => self::client_id(),
      "access_token" => Encryption::encrypt($data["access_token"]),
      "refresh_token" => Encryption::encrypt((string) ($data["refresh_token"] ?? "")),
      "dpop_jwk" => $flow["dpop_jwk"],
      "expires_at" => time() + (int) ($data["expires_in"] ?? 300),
      "needs_reauth" => "",
    ], false);

    // A new session starts a new renewal history.
    update_option(self::STATUS_OPTION, ["last_success" => time()], false);

    if (!wp_next_scheduled("wireservice_refresh_token")) {
      wp_schedule_event(time(), "twicedaily", "wireservice_refresh_token");
    }

    return true;
  }

  /**
   * Get a valid access token, refreshing it when it is about to expire.
   *
   * @return string|\WP_Error
   */
  public function get_access_token()
  {
    $connection = $this->read_connection();

    if (!$this->is_connected()) {
      return empty($connection["needs_reauth"]) && empty($connection["access_token"])
        ? new \WP_Error("not_connected", __("Not connected to AT Protocol.", "wireservice"))
        : new \WP_Error("wireservice_needs_reauth", __("Your AT Protocol session has expired. Reconnect Wireservice to resume publishing.", "wireservice"));
    }

    if ((int) $connection["expires_at"] < time() + 300) {
      $result = $this->refresh();
      if (is_wp_error($result)) {
        return $result;
      }
      $connection = $this->read_connection();
    }

    return $this->decrypt_field($connection, "access_token");
  }

  /**
   * The session's DPoP private key.
   *
   * @return array|\WP_Error
   */
  public function get_dpop_jwk()
  {
    $json = $this->decrypt_field($this->read_connection(), "dpop_jwk");
    return is_wp_error($json) ? $json : json_decode($json, true);
  }

  /**
   * Refresh the access token.
   *
   * The auth server rotates the refresh token on every use and treats a
   * reused one as a replay that ends the session, so only one process may
   * refresh at a time.
   *
   * @return true|\WP_Error
   */
  public function refresh()
  {
    if (!$this->lock()) {
      // Another process is refreshing. Wait briefly for it to store the new token.
      for ($i = 0; $i < 10; $i++) {
        sleep(1);
        $connection = $this->read_connection();
        if ((int) ($connection["expires_at"] ?? 0) > time() + 300) {
          return true;
        }
      }
      return new \WP_Error("wireservice_refresh_locked", __("A token refresh is already in progress. Try again shortly.", "wireservice"));
    }

    try {
      $connection = $this->read_connection();

      // Another process may have refreshed between our expiry check and taking the lock.
      if ((int) ($connection["expires_at"] ?? 0) > time() + 300) {
        return true;
      }

      $result = $this->refresh_locked($connection);

      if (is_wp_error($result)) {
        $data = $result->get_error_data();
        $this->record_failure($connection, is_array($data) && !empty($data["refresh_error"])
          ? $data["refresh_error"]
          : $result->get_error_code() . ($result->get_error_code() === "http_request_failed" ? ": " . $result->get_error_message() : ""));
      }

      return $result;
    } finally {
      $this->unlock();
    }
  }

  /**
   * Refresh under the lock. Call only through refresh().
   *
   * @param array $connection Connection read after taking the lock.
   * @return true|\WP_Error
   */
  private function refresh_locked(array $connection)
  {
    if (!$this->is_connected()) {
      return new \WP_Error("wireservice_needs_reauth", __("Your AT Protocol session has expired. Reconnect Wireservice to resume publishing.", "wireservice"));
    }

    $refresh_token = $this->decrypt_field($connection, "refresh_token");
    if (is_wp_error($refresh_token)) {
      return $refresh_token;
    }
    $dpop_jwk = $this->get_dpop_jwk();
    if (is_wp_error($dpop_jwk)) {
      return $dpop_jwk;
    }
    if ($refresh_token === "") {
      $this->mark_needs_reauth("expired");
      return new \WP_Error("wireservice_needs_reauth", __("Your AT Protocol session has expired. Reconnect Wireservice to resume publishing.", "wireservice"));
    }

    $result = $this->auth_post($connection["token_endpoint"], [
      "grant_type" => "refresh_token",
      "refresh_token" => $refresh_token,
      "client_id" => $connection["client_id"],
    ], $dpop_jwk, $connection["issuer"], self::REFRESH_TIMEOUT);

    if (is_wp_error($result)) {
      return $result;
    }

    $data = $result["data"];
    $error = is_string($data["error"] ?? null) ? $data["error"] : "";

    if (empty($data["access_token"]) || !is_string($data["access_token"])) {
      if ($error === "invalid_grant") {
        $this->mark_needs_reauth("expired");
        return new \WP_Error("wireservice_needs_reauth", __("Your AT Protocol session has expired. Reconnect Wireservice to resume publishing.", "wireservice"), ["refresh_error" => $error]);
      }

      // A moved client_id (domain or permalink change) can only be fixed by connecting under the new one.
      if (in_array($error, self::CLIENT_CONFIG_ERRORS, true) && $connection["client_id"] !== self::client_id()) {
        $this->mark_needs_reauth("client_id_changed");
      }

      $error_obj = self::server_error($result, __("Token refresh failed.", "wireservice"));
      $error_obj->add_data([
        "status" => $result["status"],
        "refresh_error" => $error !== "" ? $error : "http_" . $result["status"],
      ]);
      return $error_obj;
    }

    if (isset($data["sub"]) && $data["sub"] !== $connection["did"]) {
      $this->mark_needs_reauth("account_mismatch");
      $this->revoke($connection["revocation_endpoint"], $data["refresh_token"] ?? "", $dpop_jwk, $connection["issuer"]);
      return new \WP_Error("wireservice_needs_reauth", __("The authorization server answered for a different account. Reconnect Wireservice.", "wireservice"), ["refresh_error" => "account_mismatch"]);
    }

    // Disconnected or reconnected while the request was in flight: this session is gone, drop its tokens.
    $current = $this->read_connection();
    if (($current["refresh_token"] ?? null) !== $connection["refresh_token"]) {
      return new \WP_Error("wireservice_session_replaced", __("The connection changed during the token refresh.", "wireservice"));
    }

    $current["access_token"] = Encryption::encrypt($data["access_token"]);
    if (!empty($data["refresh_token"]) && is_string($data["refresh_token"])) {
      $current["refresh_token"] = Encryption::encrypt($data["refresh_token"]);
    }
    $current["expires_at"] = time() + (int) ($data["expires_in"] ?? 300);
    update_option(self::OPTION, $current, false);

    update_option(self::STATUS_OPTION, array_merge($this->refresh_status(), ["last_success" => time()]), false);

    return true;
  }

  /**
   * POST to an authorization server endpoint with DPoP and client authentication.
   *
   * Retries once when the server asks for a DPoP nonce.
   *
   * @param string $url      Endpoint.
   * @param array  $body     Form fields, including client_id.
   * @param array  $dpop_jwk Session DPoP private key.
   * @param string $issuer   Issuer, the client assertion audience.
   * @param int    $timeout  Seconds per request.
   * @return array{status: int, data: array}|\WP_Error
   */
  private function auth_post(string $url, array $body, array $dpop_jwk, string $issuer, int $timeout = 15)
  {
    for ($attempt = 0; ; $attempt++) {
      $signed = ClientAuth::sign_request($body, $issuer);
      if (is_wp_error($signed)) {
        return $signed;
      }

      $proof = DPoP::generate_proof($dpop_jwk, "POST", $url);
      if ($proof === false) {
        return new \WP_Error("wireservice_dpop", __("Could not create a DPoP proof.", "wireservice"));
      }

      $response = wp_safe_remote_post($url, [
        "headers" => ["DPoP" => $proof],
        "body" => $signed,
        "timeout" => $timeout,
        "redirection" => 0,
      ]);
      if (is_wp_error($response)) {
        return $response;
      }

      $nonce = wp_remote_retrieve_header($response, "dpop-nonce");
      if (is_string($nonce) && $nonce !== "") {
        DPoP::store_nonce($dpop_jwk, $url, $nonce);
      }

      $status = (int) wp_remote_retrieve_response_code($response);
      $data = json_decode(wp_remote_retrieve_body($response), true);
      $data = is_array($data) ? $data : [];

      if ($attempt === 0 && ($data["error"] ?? "") === "use_dpop_nonce" && $nonce) {
        continue;
      }

      return ["status" => $status, "data" => $data];
    }
  }

  /**
   * Best-effort revocation of a refresh token (RFC 7009).
   *
   * @param string $endpoint      Revocation endpoint; empty to skip.
   * @param mixed  $refresh_token Plaintext refresh token.
   * @param array  $dpop_jwk      Session DPoP key.
   * @param string $issuer        Issuer.
   * @return void
   */
  private function revoke(string $endpoint, $refresh_token, array $dpop_jwk, string $issuer): void
  {
    if ($endpoint === "" || !is_string($refresh_token) || $refresh_token === "") {
      return;
    }

    $this->auth_post($endpoint, [
      "token" => $refresh_token,
      "token_type_hint" => "refresh_token",
      "client_id" => self::client_id(),
    ], $dpop_jwk, $issuer, 5);
  }

  /**
   * Handle the Disconnect button.
   *
   * @return void
   */
  public function handle_disconnect(): void
  {
    if (!current_user_can("manage_options")) {
      wp_die(esc_html__("You do not have permission to do this.", "wireservice"));
    }

    check_admin_referer("wireservice_disconnect", "wireservice_nonce");

    $this->disconnect();

    wp_safe_redirect(admin_url("options-general.php?page=wireservice&disconnected=1"));
    exit();
  }

  /**
   * Revoke the session where possible and remove it.
   *
   * @return void
   */
  public function disconnect(): void
  {
    $connection = $this->read_connection();
    $refresh_token = $this->decrypt_field($connection, "refresh_token");
    $dpop_jwk = $this->get_dpop_jwk();

    if (!is_wp_error($refresh_token) && is_array($dpop_jwk)) {
      $this->revoke($connection["revocation_endpoint"] ?? "", $refresh_token, $dpop_jwk, $connection["issuer"] ?? "");
    }

    delete_option(self::OPTION);
    delete_option(self::STATUS_OPTION);
  }

  /**
   * Whether there is a usable session.
   *
   * Connections made through the old AIP service have no token_endpoint and
   * count as needing a reconnect.
   *
   * @return bool
   */
  public function is_connected(): bool
  {
    $connection = $this->read_connection();
    return !empty($connection["access_token"]) &&
      !empty($connection["token_endpoint"]) &&
      empty($connection["needs_reauth"]);
  }

  /**
   * Why a stored connection can no longer be used.
   *
   * @return string Empty when connected or never connected; otherwise
   *                legacy, expired, key_changed, account_mismatch, or client_id_changed.
   */
  public function reauth_reason(): string
  {
    $connection = $this->read_connection();
    if (empty($connection["access_token"])) {
      return "";
    }
    if (empty($connection["token_endpoint"])) {
      return "legacy";
    }
    return (string) ($connection["needs_reauth"] ?? "");
  }

  /**
   * Get the current connection info.
   *
   * @return array
   */
  public function get_connection(): array
  {
    return $this->read_connection();
  }

  /**
   * Outcome of recent renewals: last_success, last_failure, last_error.
   *
   * @return array
   */
  public function refresh_status(): array
  {
    $status = get_option(self::STATUS_OPTION, []);
    return is_array($status) ? $status : [];
  }

  /**
   * Read the connection, bypassing the object cache another process may have made stale.
   *
   * @return array
   */
  private function read_connection(): array
  {
    wp_cache_delete(self::OPTION, "options");
    $connection = get_option(self::OPTION, []);
    return is_array($connection) ? $connection : [];
  }

  /**
   * Decrypt a connection field. Failure means the WordPress salts changed, which no retry fixes.
   *
   * @param array  $connection Connection row.
   * @param string $field      Field name.
   * @return string|\WP_Error
   */
  private function decrypt_field(array $connection, string $field)
  {
    $value = Encryption::decrypt((string) ($connection[$field] ?? ""));
    if ($value === false) {
      $this->mark_needs_reauth("key_changed");
      return new \WP_Error("wireservice_needs_reauth", __("Wireservice can no longer read its saved login, usually because the site's security keys changed. Reconnect to resume publishing.", "wireservice"));
    }
    return $value;
  }

  /**
   * Flag the session as needing a reconnect, keeping the row for its handle and DID.
   *
   * @param string $reason Reason code.
   * @return void
   */
  private function mark_needs_reauth(string $reason): void
  {
    $connection = $this->read_connection();
    if (!empty($connection)) {
      $connection["needs_reauth"] = $reason;
      update_option(self::OPTION, $connection, false);
    }
  }

  /**
   * Record a failed renewal for Site Health, unless the session has since been replaced.
   *
   * @param array  $connection Connection the attempt used.
   * @param string $error      Error code or description.
   * @return void
   */
  private function record_failure(array $connection, string $error): void
  {
    if (($this->read_connection()["refresh_token"] ?? null) !== ($connection["refresh_token"] ?? null)) {
      return;
    }
    update_option(self::STATUS_OPTION, array_merge($this->refresh_status(), [
      "last_failure" => time(),
      "last_error" => $error,
    ]), false);
  }

  /**
   * Take the cross-process refresh lock.
   *
   * INSERT IGNORE on the options table's unique key is atomic on every
   * database WordPress supports. An expired lock is reclaimed with a
   * compare-and-swap so two processes cannot both take it.
   *
   * @return bool
   */
  private function lock(): bool
  {
    global $wpdb;
    $expires = (string) (time() + self::LOCK_TTL);

    // phpcs:disable WordPress.DB.DirectDatabaseQuery
    $inserted = $wpdb->query($wpdb->prepare(
      "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
      self::LOCK_OPTION,
      $expires,
    ));
    if ((int) $inserted === 1) {
      $this->lock_value = $expires;
      return true;
    }

    $existing = (string) $wpdb->get_var($wpdb->prepare(
      "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
      self::LOCK_OPTION,
    ));
    if ((int) $existing > time()) {
      return false;
    }

    $stolen = $wpdb->query($wpdb->prepare(
      "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
      $expires,
      self::LOCK_OPTION,
      $existing,
    ));
    // phpcs:enable

    if ((int) $stolen !== 1) {
      return false;
    }
    $this->lock_value = $expires;
    return true;
  }

  /**
   * Release the refresh lock.
   *
   * @return void
   */
  private function unlock(): void
  {
    global $wpdb;
    // A process that overran its lock must not release the successor's.
    $wpdb->delete($wpdb->options, ["option_name" => self::LOCK_OPTION, "option_value" => $this->lock_value]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    $this->lock_value = "";
  }

  /**
   * Turn an unsuccessful auth server response into an error.
   *
   * @param array  $result   Result from auth_post().
   * @param string $fallback Message when the server gives none.
   * @return \WP_Error
   */
  private static function server_error(array $result, string $fallback): \WP_Error
  {
    $message = $result["data"]["error_description"] ?? ($result["data"]["error"] ?? "");
    return new \WP_Error(
      "wireservice_oauth",
      is_string($message) && $message !== "" ? $message : $fallback,
      ["status" => $result["status"]],
    );
  }

  /**
   * Base64url-encode without padding.
   *
   * @param string $bytes Raw bytes.
   * @return string
   */
  private static function base64url(string $bytes): string
  {
    return rtrim(strtr(base64_encode($bytes), "+/", "-_"), "=");
  }
}
