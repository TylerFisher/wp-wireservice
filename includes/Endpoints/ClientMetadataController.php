<?php
declare(strict_types=1);
/**
 * Serves the OAuth client metadata document. Its URL is the client_id, so
 * the route is a public contract: moving it disconnects every site.
 *
 * @package Wireservice
 */

namespace Wireservice\Endpoints;

if (! defined('ABSPATH')) {
  exit;
}

use Wireservice\ClientAuth;
use Wireservice\ConnectionsManager;
use WP_REST_Response;
use WP_REST_Server;

class ClientMetadataController extends \WP_REST_Controller
{
  protected $namespace = "wireservice/v1";

  protected $rest_base = "client-metadata";

  /**
   * Register the route.
   *
   * @return void
   */
  public function register_routes(): void
  {
    register_rest_route($this->namespace, "/" . $this->rest_base, [
      [
        "methods" => WP_REST_Server::READABLE,
        "callback" => [$this, "get_metadata"],
        "permission_callback" => "__return_true",
      ],
    ]);
  }

  /**
   * Return the client metadata.
   *
   * @return WP_REST_Response|\WP_Error
   */
  public function get_metadata()
  {
    $jwks = ClientAuth::jwks();
    if (is_wp_error($jwks)) {
      return new \WP_Error("wireservice_client_metadata_unavailable", __("The client metadata cannot be served right now.", "wireservice"), ["status" => 500]);
    }

    $response = new WP_REST_Response([
      "client_id" => ConnectionsManager::client_id(),
      "client_name" => wp_strip_all_tags(html_entity_decode(get_bloginfo("name"), ENT_QUOTES, "UTF-8")) . " (Wireservice)",
      "client_uri" => home_url("/"),
      "redirect_uris" => [ConnectionsManager::redirect_uri()],
      "grant_types" => ["authorization_code", "refresh_token"],
      "response_types" => ["code"],
      // Must match the scope requested in ConnectionsManager::start_authorization().
      "scope" => ConnectionsManager::SCOPES,
      "dpop_bound_access_tokens" => true,
      "application_type" => "web",
      "token_endpoint_auth_method" => "private_key_jwt",
      "token_endpoint_auth_signing_alg" => "ES256",
      "jwks" => $jwks,
    ]);

    // Keep caches between the auth server and this site shorter than the auth server's own metadata cache.
    $response->header("Cache-Control", "public, max-age=300");

    return $response;
  }
}
