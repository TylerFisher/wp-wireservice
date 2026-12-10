<?php
declare(strict_types=1);

/**
 * Regression test for plain-text normalization in site.standard.document records.
 *
 * Run from the plugin root with:
 * php tests/document-record-normalization.php
 */

define('ABSPATH', dirname(__DIR__) . '/');

class WP_Post
{
  public int $ID = 6504;
  public string $post_content = '<p>Body &amp; &#8220;quotes&#8221; &#8211; text</p>';
  public string $post_date_gmt = '2026-05-28 16:40:33';
  public string $post_modified_gmt = '2026-05-28 16:40:33';
}

$test_title = 'FR#164 &#8211; The Pope on Defederation';

function get_option(string $name, mixed $default = false): mixed
{
  if ($name === 'wireservice_doc_settings') {
    return [
      'enabled' => '1',
      'title_source' => 'wordpress_title',
      'description_source' => 'wordpress_excerpt',
      'image_source' => 'none',
      'include_content' => '1',
    ];
  }

  return $default;
}

function wp_parse_args(array $args, array $defaults = []): array
{
  return array_merge($defaults, $args);
}

function get_post_meta(int $post_id, string $key, bool $single = true): string
{
  return '';
}

function get_the_title(WP_Post|int $post): string
{
  global $test_title;

  return $test_title;
}

function get_the_excerpt(WP_Post $post): string
{
  return 'Rock &amp; roll &#8211; excerpt';
}

function get_the_date(string $format, WP_Post $post): string
{
  return '2026-05-28T16:40:33+00:00';
}

function get_the_modified_date(string $format, WP_Post $post): string
{
  return '2026-05-28T16:40:33+00:00';
}

function get_permalink(WP_Post $post): string
{
  return 'https://example.com/reports/fr164-the-pope-on-defederation/';
}

function home_url(): string
{
  return 'https://example.com';
}

function strip_shortcodes(string $content): string
{
  return $content;
}

function wp_strip_all_tags(string $content): string
{
  return strip_tags($content);
}

function get_the_tags(int $post_id): array
{
  return [(object) ['name' => 'AT&amp;Proto']];
}

function get_the_category(int $post_id): array
{
  return [
    (object) ['name' => 'Weekly Report'],
    (object) ['name' => 'Uncategorized'],
  ];
}

function is_wp_error(mixed $thing): bool
{
  return false;
}

function get_post_thumbnail_id(int $post_id): int
{
  return 0;
}

function assert_same(mixed $expected, mixed $actual, string $message): void
{
  if ($expected !== $actual) {
    fwrite(STDERR, $message . PHP_EOL);
    fwrite(STDERR, 'Expected: ' . var_export($expected, true) . PHP_EOL);
    fwrite(STDERR, 'Actual:   ' . var_export($actual, true) . PHP_EOL);
    exit(1);
  }
}

require_once dirname(__DIR__) . '/includes/API.php';
require_once dirname(__DIR__) . '/includes/Publication.php';
require_once dirname(__DIR__) . '/includes/SourceOptions.php';
require_once dirname(__DIR__) . '/includes/Document.php';

class TestApi extends Wireservice\API
{
  public function __construct()
  {
  }
}

class TestPublication extends Wireservice\Publication
{
  public function __construct()
  {
  }

  public function get_at_uri(): ?string
  {
    return 'at://did:plc:example/site.standard.publication/abc123';
  }

  public function get_publication_data(): array
  {
    return ['url' => 'https://example.com'];
  }
}

$document = new Wireservice\Document(new TestApi(), new TestPublication());
$record = $document->build_record(new WP_Post());

assert_same('FR#164 – The Pope on Defederation', $record['title'], 'Document title should be plain text, not HTML-escaped text.');
assert_same('Rock & roll – excerpt', $record['description'], 'Document description should be plain text, not HTML-escaped text.');
assert_same('Body & “quotes” – text', $record['textContent'], 'Text content should be plain text, not HTML-escaped text.');
assert_same(['AT&Proto', 'Weekly Report'], array_values($record['tags']), 'Tags should be plain text, not HTML-escaped text.');

$test_title = str_repeat('a', 4999) . '&#8211;x';
$record = $document->build_record(new WP_Post());
assert_same(str_repeat('a', 4999) . '–', $record['title'], 'Document title should decode HTML entities before truncating.');

$test_title = 'I <3 PHP';
$record = $document->build_record(new WP_Post());
assert_same('I <3 PHP', $record['title'], 'Literal "<" in titles must survive.');

fwrite(STDOUT, "document-record-normalization: ok\n");
