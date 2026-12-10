<?php
declare(strict_types=1);
/**
 * Site Health test and admin notice for the AT Protocol connection.
 *
 * @package Wireservice
 */

namespace Wireservice;

if (! defined('ABSPATH')) {
  exit;
}

class HealthCheck
{
  /**
   * A login not renewed for this long is at risk: the refresh cron runs twice a day.
   */
  private const STALE_AFTER = DAY_IN_SECONDS;

  public function __construct(private ConnectionsManager $connections_manager) {}

  /**
   * Register hooks.
   *
   * @return void
   */
  public function init(): void
  {
    add_filter("site_status_tests", [$this, "add_tests"]);
    add_action("admin_notices", [$this, "admin_notice"]);
  }

  /**
   * Add the connection test.
   *
   * @param array $tests Site Health tests.
   * @return array
   */
  public function add_tests(array $tests): array
  {
    $tests["direct"]["wireservice_connection"] = [
      "label" => __("Wireservice connection", "wireservice"),
      "test" => [$this, "test_connection"],
    ];
    return $tests;
  }

  /**
   * Site Health test result for the connection.
   *
   * @return array
   */
  public function test_connection(): array
  {
    $result = [
      "label" => __("Wireservice is connected to AT Protocol", "wireservice"),
      "status" => "good",
      "badge" => ["label" => __("Wireservice", "wireservice"), "color" => "blue"],
      "description" => "<p>" . esc_html__("Wireservice is connected and renewing its login normally.", "wireservice") . "</p>",
      "actions" => "",
      "test" => "wireservice_connection",
    ];

    $settings_link = sprintf(
      '<p><a href="%s">%s</a></p>',
      esc_url(admin_url("options-general.php?page=wireservice")),
      esc_html__("Manage your Wireservice connection", "wireservice"),
    );

    $reason = $this->connections_manager->reauth_reason();
    if ($reason !== "") {
      $result["status"] = "critical";
      $result["badge"]["color"] = "red";
      $result["label"] = __("Wireservice needs to be reconnected", "wireservice");
      $result["description"] = "<p>" . esc_html($this->reauth_text($reason)) . "</p>";
      $result["actions"] = $settings_link;
      return $result;
    }

    if (!$this->connections_manager->is_connected()) {
      $result["status"] = "recommended";
      $result["label"] = __("Wireservice is not connected", "wireservice");
      $result["description"] = "<p>" . esc_html__("Connect an AT Protocol account to publish your site and posts as standard.site records.", "wireservice") . "</p>";
      $result["actions"] = $settings_link;
      return $result;
    }

    $status = $this->connections_manager->refresh_status();
    $blocker = $this->renewal_blocker($status);

    if ($blocker === "signing_key") {
      $result["status"] = "critical";
      $result["badge"]["color"] = "red";
      $result["label"] = __("Wireservice cannot read its signing key", "wireservice");
      $result["description"] = "<p>" . esc_html__("Wireservice cannot read the key it signs in with, usually because the site's security keys changed. Your login cannot renew. Disconnect and connect again to create a new key.", "wireservice") . "</p>";
      $result["actions"] = $settings_link;
    } elseif ($blocker === "client_configuration") {
      $result["status"] = "critical";
      $result["badge"]["color"] = "red";
      $result["label"] = __("Your account's server rejected this site's login setup", "wireservice");
      $result["description"] = sprintf(
        "<p>%s</p><p>%s</p>",
        esc_html__("The site is still connected, but your account's server refused the last login renewal. Wireservice retries automatically, and this clears once a renewal succeeds.", "wireservice"),
        sprintf(
          /* translators: 1: the client metadata URL */
          esc_html__("Your account's server must be able to load %1\$s. A firewall, security plugin, bot protection (such as Cloudflare's), or a plugin that restricts the REST API may be blocking it.", "wireservice"),
          "<code>" . esc_html(ConnectionsManager::client_id()) . "</code>",
        ),
      );
    } elseif ($this->is_failing($status)) {
      $result["status"] = "recommended";
      $result["badge"]["color"] = "orange";
      $result["label"] = __("Wireservice could not renew its login recently", "wireservice");
      $result["description"] = sprintf(
        "<p>%s</p><p><code>%s</code></p>",
        esc_html__("The site is still connected, but the last login renewal failed. Wireservice retries automatically. If this keeps happening, the login will expire and you will need to reconnect. Error:", "wireservice"),
        esc_html((string) ($status["last_error"] ?? "")),
      );
    } elseif ((int) ($status["last_success"] ?? 0) < time() - self::STALE_AFTER) {
      $result["status"] = "recommended";
      $result["badge"]["color"] = "orange";
      $result["label"] = __("Wireservice has not renewed its login recently", "wireservice");
      $result["description"] = "<p>" . esc_html__("The login has not renewed in over a day. Low-traffic sites can miss WordPress scheduled tasks, which lets the login expire. Run WordPress cron from a server cron job so renewals happen reliably.", "wireservice") . "</p>";
      $result["actions"] = sprintf(
        '<p><a href="%s" target="_blank" rel="noopener">%s</a></p>',
        esc_url("https://developer.wordpress.org/plugins/cron/hooking-wp-cron-into-the-system-task-scheduler/"),
        esc_html__("How to set up a server cron job", "wireservice"),
      );
    }

    return $result;
  }

  /**
   * Admin notice when the login can no longer be renewed.
   *
   * @return void
   */
  public function admin_notice(): void
  {
    if (!current_user_can("manage_options")) {
      return;
    }

    $broken = $this->connections_manager->reauth_reason() !== "" ||
      ($this->connections_manager->is_connected() &&
        $this->renewal_blocker($this->connections_manager->refresh_status()) !== "");
    if (!$broken) {
      return;
    }

    printf(
      '<div class="notice notice-error"><p>%s <a href="%s">%s</a></p></div>',
      esc_html__("Wireservice can no longer renew its AT Protocol login, so posts are not being published.", "wireservice"),
      esc_url(admin_url("site-health.php")),
      esc_html__("See Site Health for details.", "wireservice"),
    );
  }

  /**
   * Why renewal cannot succeed without the admin acting.
   *
   * @param array $status Refresh status.
   * @return string signing_key, client_configuration, or empty.
   */
  private function renewal_blocker(array $status): string
  {
    if (!$this->is_failing($status)) {
      return "";
    }
    $error = (string) ($status["last_error"] ?? "");
    if ($error === ClientAuth::KEY_ERROR) {
      return "signing_key";
    }
    return in_array($error, ConnectionsManager::CLIENT_CONFIG_ERRORS, true) ? "client_configuration" : "";
  }

  /**
   * Whether the latest renewal attempt failed.
   *
   * @param array $status Refresh status.
   * @return bool
   */
  private function is_failing(array $status): bool
  {
    return (int) ($status["last_failure"] ?? 0) > (int) ($status["last_success"] ?? 0);
  }

  /**
   * Explanation for a reconnect reason.
   *
   * @param string $reason Reason from ConnectionsManager::reauth_reason().
   * @return string
   */
  private function reauth_text(string $reason): string
  {
    return match ($reason) {
      "legacy" => __("Wireservice now signs in directly with your account's server instead of through the AIP service. Connect again once to switch over.", "wireservice"),
      "key_changed" => __("Wireservice can no longer read its saved login, usually because the site's security keys in wp-config.php changed. Connect again to resume publishing.", "wireservice"),
      "account_mismatch" => __("Your account's server answered for a different account than the one connected. Connect again to resume publishing.", "wireservice"),
      "client_id_changed" => __("The site's address changed since it connected, so your account's server no longer recognizes it. Connect again to resume publishing.", "wireservice"),
      default => __("Your AT Protocol login expired or was revoked. Connect again to resume publishing.", "wireservice"),
    };
  }
}
