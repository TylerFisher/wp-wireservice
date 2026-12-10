<?php
declare(strict_types=1);

/**
 * Checks that client assertions verify against the published JWKS.
 *
 * Run from the plugin root after `composer install`:
 * php tests/oauth-client-auth.php
 */

define('ABSPATH', dirname(__DIR__) . '/');
define('AUTH_KEY', 'test-auth-key');
define('AUTH_SALT', 'test-auth-salt');

require dirname(__DIR__) . '/vendor/autoload.php';

$options = [];

function get_option(string $name, mixed $default = false): mixed
{
  global $options;
  return $options[$name] ?? $default;
}

function delete_option(string $name): bool
{
  global $options;
  unset($options[$name]);
  return true;
}

function wp_cache_delete(string $key, string $group = ''): bool
{
  return true;
}

function wp_json_encode(mixed $data): string|false
{
  return json_encode($data);
}

function __(string $text, string $domain = ''): string
{
  return $text;
}

function is_wp_error(mixed $thing): bool
{
  return $thing instanceof WP_Error;
}

class WP_Error
{
  public function __construct(public string $code = '', public string $message = '') {}
}

// Just enough of $wpdb for ClientAuth's INSERT IGNORE.
$wpdb = new class {
  public string $options = 'wp_options';

  public function prepare(string $query, ...$args): array
  {
    return $args;
  }

  public function query(array $args): int
  {
    global $options;
    [$name, $value] = $args;
    if (isset($options[$name])) {
      return 0;
    }
    $options[$name] = $value;
    return 1;
  }
};

function check(bool $condition, string $message): void
{
  if (!$condition) {
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
  }
}

use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\Signature\Algorithm\ES256;
use Jose\Component\Signature\JWSVerifier;
use Jose\Component\Signature\Serializer\CompactSerializer;
use Wireservice\ClientAuth;

$client_id = 'https://example.com/wp-json/wireservice/v1/client-metadata';
$issuer = 'https://bsky.social';

$body = ClientAuth::sign_request(['client_id' => $client_id, 'grant_type' => 'refresh_token'], $issuer);
check(is_array($body), 'sign_request should succeed');
check($body['client_assertion_type'] === 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer', 'assertion type');

$jwks = ClientAuth::jwks();
check(!isset($jwks['keys'][0]['d']), 'JWKS must not publish the private key');

$jws = (new CompactSerializer())->unserialize($body['client_assertion']);
$key = new JWK($jwks["keys"][0]);
check((new JWSVerifier(new AlgorithmManager([new ES256()])))->verifyWithKey($jws, $key, 0), 'assertion must verify against the JWKS');
check($jws->getSignature(0)->getProtectedHeader()['kid'] === $jwks['keys'][0]['kid'], 'kid must match the JWKS');

$claims = json_decode($jws->getPayload(), true);
check($claims['iss'] === $client_id && $claims['sub'] === $client_id, 'iss and sub are the client_id');
check($claims['aud'] === $issuer, 'aud is the issuer');
check($claims['exp'] - $claims['iat'] === 60, 'assertion lives 60 seconds');

$second = ClientAuth::sign_request(['client_id' => $client_id], $issuer);
$second_claims = json_decode((new CompactSerializer())->unserialize($second['client_assertion'])->getPayload(), true);
check($second_claims['jti'] !== $claims['jti'], 'each assertion has a fresh jti');
check(ClientAuth::jwks() === $jwks, 'the key is reused, not regenerated');

// A key that no longer decrypts while a session depends on it is an error, not a silent new key.
$options[ClientAuth::KEY_OPTION] = 'garbage';
$options['wireservice_connection'] = ['access_token' => 'x'];
check(is_wp_error(ClientAuth::jwks()), 'unreadable key with a live session is an error');

// Without a live session it is replaced.
$options['wireservice_connection'] = [];
check(is_array(ClientAuth::jwks()), 'unreadable key without a session is replaced');

fwrite(STDOUT, "oauth-client-auth: ok\n");
