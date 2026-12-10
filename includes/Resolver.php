<?php
declare(strict_types=1);
/**
 * Resolves an AT Protocol handle to its DID, PDS, and authorization server.
 *
 * @package Wireservice
 */

namespace Wireservice;

if (! defined('ABSPATH')) {
  exit;
}

class Resolver
{
  /**
   * Resolve a handle (or DID) to everything the OAuth flow needs.
   *
   * @param string $identifier Handle such as alice.example.com, or a DID.
   * @return array{did: string, handle: string, pds_endpoint: string, auth_server: array}|\WP_Error
   */
  public static function resolve(string $identifier)
  {
    $identifier = strtolower(trim(ltrim(trim($identifier), "@")));

    $did = str_starts_with($identifier, "did:")
      ? $identifier
      : self::handle_to_did($identifier);
    if (is_wp_error($did)) {
      return $did;
    }

    $did_doc = self::get_json(self::did_doc_url($did));
    if (is_wp_error($did_doc)) {
      return $did_doc;
    }
    if (($did_doc["id"] ?? "") !== $did) {
      return new \WP_Error("wireservice_invalid_did_doc", __("The account's DID document is invalid.", "wireservice"));
    }

    $pds = self::pds_from_did_doc($did_doc);
    if (is_wp_error($pds)) {
      return $pds;
    }

    $auth_server = self::discover_auth_server($pds);
    if (is_wp_error($auth_server)) {
      return $auth_server;
    }

    // The DID document's own handle claim, falling back to what was typed.
    $handle = $identifier;
    foreach ((array) ($did_doc["alsoKnownAs"] ?? []) as $aka) {
      if (is_string($aka) && str_starts_with($aka, "at://")) {
        $handle = substr($aka, 5);
        break;
      }
    }

    return [
      "did" => $did,
      "handle" => $handle,
      "pds_endpoint" => $pds,
      "auth_server" => $auth_server,
    ];
  }

  /**
   * Resolve a handle to a DID via DNS TXT, then the HTTPS well-known file.
   *
   * @param string $handle The handle.
   * @return string|\WP_Error
   */
  private static function handle_to_did(string $handle)
  {
    if (!preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]([a-z0-9-]{0,61}[a-z0-9])?$/', $handle)) {
      return new \WP_Error("wireservice_invalid_handle", __("Enter a valid handle, such as alice.bsky.social.", "wireservice"));
    }

    $records = @dns_get_record("_atproto." . $handle, DNS_TXT); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
    foreach ((array) $records as $record) {
      if (str_starts_with($record["txt"] ?? "", "did=did:")) {
        return substr($record["txt"], 4);
      }
    }

    $response = wp_safe_remote_get("https://" . $handle . "/.well-known/atproto-did", ["timeout" => 10]);
    $body = is_wp_error($response) ? "" : trim(wp_remote_retrieve_body($response));
    if (wp_remote_retrieve_response_code($response) === 200 && preg_match('/^did:[a-z]+:[a-zA-Z0-9._:%-]+$/', $body)) {
      return $body;
    }

    return new \WP_Error(
      "wireservice_resolve_handle",
      /* translators: %s: AT Protocol handle */
      sprintf(__("Could not find an AT Protocol account for %s.", "wireservice"), $handle),
    );
  }

  /**
   * URL of a DID document.
   *
   * @param string $did did:plc or did:web identifier.
   * @return string|\WP_Error
   */
  private static function did_doc_url(string $did)
  {
    if (preg_match('/^did:plc:[a-z2-7]{24}$/', $did)) {
      return "https://plc.directory/" . $did;
    }
    if (preg_match('/^did:web:([a-z0-9.-]+)$/', $did, $m)) {
      return "https://" . $m[1] . "/.well-known/did.json";
    }
    return new \WP_Error("wireservice_unsupported_did", __("Unsupported DID method.", "wireservice"));
  }

  /**
   * Find the PDS endpoint in a DID document.
   *
   * @param array $did_doc DID document.
   * @return string|\WP_Error
   */
  private static function pds_from_did_doc(array $did_doc)
  {
    foreach ((array) ($did_doc["service"] ?? []) as $service) {
      if (
        is_array($service) &&
        str_ends_with((string) ($service["id"] ?? ""), "#atproto_pds") &&
        ($service["type"] ?? "") === "AtprotoPersonalDataServer" &&
        self::is_https_url($service["serviceEndpoint"] ?? null)
      ) {
        return rtrim($service["serviceEndpoint"], "/");
      }
    }
    return new \WP_Error("wireservice_no_pds", __("The account's DID document names no valid PDS.", "wireservice"));
  }

  /**
   * Discover the PDS's authorization server and fetch its metadata.
   *
   * @param string $pds PDS base URL.
   * @return array|\WP_Error Server metadata; `issuer` is verified to match.
   */
  private static function discover_auth_server(string $pds)
  {
    $resource = self::get_json($pds . "/.well-known/oauth-protected-resource");
    if (is_wp_error($resource)) {
      return $resource;
    }

    $issuer = $resource["authorization_servers"][0] ?? null;
    if (!self::is_https_url($issuer)) {
      return new \WP_Error("wireservice_no_auth_server", __("The PDS did not advertise a valid authorization server.", "wireservice"));
    }

    $meta = self::get_json(rtrim($issuer, "/") . "/.well-known/oauth-authorization-server");
    if (is_wp_error($meta)) {
      return $meta;
    }

    $endpoints = ["token_endpoint", "authorization_endpoint", "pushed_authorization_request_endpoint"];
    $valid = ($meta["issuer"] ?? null) === $issuer;
    foreach ($endpoints as $endpoint) {
      $valid = $valid && self::is_https_url($meta[$endpoint] ?? null);
    }
    if (!$valid) {
      return new \WP_Error("wireservice_invalid_auth_server", __("The authorization server's metadata is invalid.", "wireservice"));
    }

    if (!self::is_https_url($meta["revocation_endpoint"] ?? null)) {
      unset($meta["revocation_endpoint"]);
    }

    return $meta;
  }

  /**
   * GET a JSON document over HTTPS.
   *
   * @param string|\WP_Error $url URL, or an error to pass through.
   * @return array|\WP_Error
   */
  private static function get_json($url)
  {
    if (is_wp_error($url)) {
      return $url;
    }

    $response = wp_safe_remote_get($url, ["timeout" => 10, "redirection" => 0]);
    if (is_wp_error($response)) {
      return $response;
    }

    $status = (int) wp_remote_retrieve_response_code($response);
    $body = json_decode(wp_remote_retrieve_body($response), true);
    if ($status !== 200 || !is_array($body)) {
      return new \WP_Error(
        "wireservice_upstream_error",
        /* translators: 1: URL, 2: HTTP status code */
        sprintf(__("Could not load %1\$s (HTTP %2\$d).", "wireservice"), $url, $status),
      );
    }

    return $body;
  }

  /**
   * Whether a value is an https URL.
   *
   * @param mixed $url Candidate.
   * @return bool
   */
  private static function is_https_url($url): bool
  {
    return is_string($url) && str_starts_with($url, "https://") && wp_http_validate_url($url) !== false;
  }
}
