<?php
declare(strict_types=1);
/**
 * Confidential OAuth client authentication (private_key_jwt).
 *
 * The site holds one ES256 signing key. Its public half is published in the
 * client metadata JWKS; the private half signs a short-lived client assertion
 * for every request to the authorization server. It is separate from the
 * per-session DPoP key, as AT Protocol OAuth requires.
 *
 * @package Wireservice
 */

namespace Wireservice;

if (! defined('ABSPATH')) {
  exit;
}

use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\KeyManagement\JWKFactory;
use Jose\Component\Signature\Algorithm\ES256;
use Jose\Component\Signature\JWSBuilder;
use Jose\Component\Signature\Serializer\CompactSerializer;

class ClientAuth
{
  public const KEY_OPTION = "wireservice_client_key";

  /**
   * Error code for a stored key that can no longer be read.
   */
  public const KEY_ERROR = "wireservice_client_key";

  /**
   * Add client-assertion fields to an authorization server request body.
   *
   * Call again for every retry: each assertion has a unique jti.
   *
   * @param array  $body   Request body carrying client_id.
   * @param string $issuer Authorization server issuer (the assertion audience).
   * @return array|\WP_Error
   */
  public static function sign_request(array $body, string $issuer)
  {
    $key = self::key();
    if (is_wp_error($key)) {
      return $key;
    }

    $now = time();
    $claims = [
      "iss" => $body["client_id"],
      "sub" => $body["client_id"],
      "aud" => $issuer,
      "jti" => bin2hex(random_bytes(16)),
      "iat" => $now,
      "exp" => $now + 60,
    ];

    try {
      $jws = (new JWSBuilder(new AlgorithmManager([new ES256()])))
        ->create()
        ->withPayload((string) wp_json_encode($claims))
        ->addSignature($key, ["alg" => "ES256", "typ" => "JWT", "kid" => self::key_id($key)])
        ->build();
      $body["client_assertion"] = (new CompactSerializer())->serialize($jws, 0);
    } catch (\Throwable $e) {
      return new \WP_Error("wireservice_client_assertion", $e->getMessage());
    }

    $body["client_assertion_type"] = "urn:ietf:params:oauth:client-assertion-type:jwt-bearer";

    return $body;
  }

  /**
   * Public JWKS for the client metadata document.
   *
   * @return array|\WP_Error
   */
  public static function jwks()
  {
    $key = self::key();
    if (is_wp_error($key)) {
      return $key;
    }

    $public = $key->toPublic()->all();
    $public += ["kid" => self::key_id($key), "use" => "sig", "alg" => "ES256"];

    return ["keys" => [$public]];
  }

  /**
   * Load the signing key, creating it on first use.
   *
   * A key that no longer decrypts (WordPress salts changed) is replaced only
   * while no session depends on it; otherwise the error is reported so the
   * admin reconnects, which mints a new key.
   *
   * @return JWK|\WP_Error
   */
  private static function key()
  {
    $stored = get_option(self::KEY_OPTION, "");
    if (is_string($stored) && $stored !== "") {
      $json = Encryption::decrypt($stored);
      $values = $json === false ? null : json_decode($json, true);
      if (is_array($values) && ($values["crv"] ?? "") === "P-256" && !empty($values["d"])) {
        return new JWK($values);
      }

      $connection = get_option(ConnectionsManager::OPTION, []);
      if (!empty($connection["access_token"]) && empty($connection["needs_reauth"])) {
        return new \WP_Error(self::KEY_ERROR, __("Wireservice cannot read its signing key. Disconnect and connect again to create a new one.", "wireservice"));
      }
      delete_option(self::KEY_OPTION);
    }

    global $wpdb;

    // INSERT IGNORE: when two requests create a key at once, the first one stored wins and both sign with it.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    $wpdb->query($wpdb->prepare(
      "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
      self::KEY_OPTION,
      Encryption::encrypt((string) wp_json_encode(JWKFactory::createECKey("P-256")->all())),
    ));
    wp_cache_delete(self::KEY_OPTION, "options");
    wp_cache_delete("notoptions", "options");

    $json = Encryption::decrypt((string) get_option(self::KEY_OPTION, ""));
    return $json === false
      ? new \WP_Error(self::KEY_ERROR, __("The OAuth signing key could not be saved.", "wireservice"))
      : new JWK(json_decode($json, true));
  }

  /**
   * Key id published in the JWKS and set in assertion headers.
   *
   * @param JWK $key The key.
   * @return string
   */
  private static function key_id(JWK $key): string
  {
    return $key->thumbprint("sha256");
  }
}
