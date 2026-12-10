<?php
declare(strict_types=1);
/**
 * Manages site.standard.document records for WordPress posts/pages.
 *
 * @package Wireservice
 */

namespace Wireservice;

if (! defined('ABSPATH')) {
  exit;
}

use League\HTMLToMarkdown\Converter\TableConverter;
use League\HTMLToMarkdown\HtmlConverter;

class Document
{
  /**
   * The lexicon NSID for documents.
   *
   * @var string
   */
  public const LEXICON = "site.standard.document";

  /**
   * Post meta key for storing the AT-URI.
   *
   * @var string
   */
  public const META_KEY_URI = "_wireservice_document_uri";

  /**
   * Constructor.
   */
  public function __construct(
    private API $api,
    private Publication $publication,
  ) {}

  /**
   * Build a document record from a WordPress post.
   *
   * @param \WP_Post $post The WordPress post.
   * @return array The document record.
   */
  public function build_record(\WP_Post $post): array
  {
    $publication_uri = $this->publication->get_at_uri();
    $publication_data = $this->publication->get_publication_data();

    // Use AT-URI if available, otherwise fall back to publication URL.
    $site = $publication_uri ?: rtrim($publication_data["url"], "/");

    $record = [
      '$type' => self::LEXICON,
      "site" => $site,
      "title" => mb_substr(
        $this->normalize_plain_text($this->get_document_title($post)),
        0,
        5000,
      ),
      "publishedAt" => get_the_date("c", $post),
    ];

    // Add path (relative URL).
    $permalink = get_permalink($post);
    $home_url = home_url();
    if (strpos($permalink, $home_url) === 0) {
      $path = substr($permalink, strlen($home_url));
      if (!empty($path) && $path[0] !== "/") {
        $path = "/" . $path;
      }
      if (!empty($path)) {
        $record["path"] = $path;
      }
    }

    // Add description based on configured source.
    $description = $this->normalize_plain_text(
      $this->get_document_description($post),
    );
    if (!empty($description)) {
      $record["description"] = mb_substr($description, 0, 30000);
    }

    // Add the post body if enabled: plain text for search, and rich content for display.
    if ($this->should_include_content($post)) {
      $html = $this->render_content($post);
      $text_content = preg_replace(
        "/\s+/",
        " ",
        $this->normalize_plain_text(wp_strip_all_tags($html)),
      );
      if (!empty($text_content)) {
        $record["textContent"] = $text_content;

        $content = $this->build_content($html);
        if ($content !== null) {
          $record["content"] = $content;
        }
      }
    }

    // Add tags from post tags and categories.
    $tags = $this->get_post_tags($post);
    if (!empty($tags)) {
      $record["tags"] = $tags;
    }

    // Add cover image if configured.
    $cover_image = $this->get_document_cover_image($post);
    if ($cover_image) {
      $record["coverImage"] = $cover_image;
    }

    // Add updatedAt if the post was modified after publication.
    $published = strtotime($post->post_date_gmt);
    $modified = strtotime($post->post_modified_gmt);
    if ($modified > $published) {
      $record["updatedAt"] = get_the_modified_date("c", $post);
    }

    return $record;
  }

  /**
   * Get tags from a post (combines post tags and categories).
   *
   * @param \WP_Post $post The WordPress post.
   * @return array Array of tag strings.
   */
  private function get_post_tags(\WP_Post $post): array
  {
    $tags = [];

    // Get post tags.
    $post_tags = get_the_tags($post->ID);
    if ($post_tags && !is_wp_error($post_tags)) {
      foreach ($post_tags as $tag) {
        $tag_name = $this->normalize_plain_text($tag->name);
        if (!empty($tag_name)) {
          $tags[] = mb_substr($tag_name, 0, 1280);
        }
      }
    }

    // Get categories (excluding "Uncategorized").
    $categories = get_the_category($post->ID);
    if ($categories && !is_wp_error($categories)) {
      foreach ($categories as $category) {
        if (strtolower($category->name) !== "uncategorized") {
          $category_name = $this->normalize_plain_text($category->name);
          if (!empty($category_name)) {
            $tags[] = mb_substr($category_name, 0, 1280);
          }
        }
      }
    }

    return array_unique($tags);
  }

  /**
   * Normalize WordPress/Yoast-rendered text before storing it in ATProto records.
   *
   * WordPress title and metadata helpers may return strings intended for HTML
   * rendering, for example "FR#164 &#8211; The Pope on Defederation". The
   * standard.site document fields are plain text strings, not HTML, so entity
   * references must be decoded before serialization.
   *
   * @param string $text The text to normalize.
   * @return string Plain text suitable for a standard.site record field.
   */
  private function normalize_plain_text(string $text): string
  {
    if ($text === "") {
      return "";
    }

    $text = html_entity_decode(
      $text,
      ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5,
      "UTF-8",
    );
    $text = preg_replace("/[ \t]+/", " ", $text) ?? $text;

    return trim($text);
  }

  /**
   * Render the post body as a logged-out visitor sees it.
   *
   * Runs the_content with no current user, so content that membership or
   * paywall plugins hide from visitors is hidden here too.
   *
   * @param \WP_Post $post The WordPress post.
   * @return string Rendered HTML.
   */
  private function render_content(\WP_Post $post): string
  {
    $previous_user = get_current_user_id();
    $previous_post = $GLOBALS["post"] ?? null;

    wp_set_current_user(0);
    $GLOBALS["post"] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
    setup_postdata($post);

    try {
      return trim((string) apply_filters("the_content", $post->post_content));
    } finally {
      wp_set_current_user($previous_user);
      if ($previous_post instanceof \WP_Post) {
        $GLOBALS["post"] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
        setup_postdata($previous_post);
      } else {
        unset($GLOBALS["post"]);
      }
    }
  }

  /**
   * Build the document's content object in the configured format.
   *
   * @param string $html Rendered post HTML.
   * @return array|null org.wordpress.html or at.markpub.markdown, or null when there is none.
   */
  private function build_content(string $html): ?array
  {
    if (SourceOptions::get_doc_settings()["content_format"] === "markdown") {
      try {
        $converter = new HtmlConverter(["strip_tags" => true, "remove_nodes" => "script style"]);
        $converter->getEnvironment()->addConverter(new TableConverter());
        $markdown = trim($converter->convert($html));
      } catch (\Throwable $e) {
        return null;
      }

      return $markdown === "" ? null : [
        '$type' => "at.markpub.markdown",
        "text" => [
          '$type' => "at.markpub.text",
          "markdown" => $markdown,
        ],
        "flavor" => "gfm",
      ];
    }

    // The lexicon allows 100,000 graphemes. Cutting HTML would break its markup,
    // so longer posts carry only textContent. (Code points >= graphemes, so this errs short.)
    if ($html === "" || mb_strlen($html) > 100000) {
      return null;
    }

    return [
      '$type' => "org.wordpress.html",
      "html" => $html,
    ];
  }

  /**
   * Check whether full content should be included for this post.
   *
   * @param \WP_Post $post The WordPress post.
   * @return bool True if full content should be included.
   */
  private function should_include_content(\WP_Post $post): bool
  {
    $override = get_post_meta($post->ID, "_wireservice_include_content", true);
    $doc = SourceOptions::get_doc_settings();
    $value = $override !== "" ? $override : $doc["include_content"];

    // Password-protected content must not leave the site.
    return $value === "1" && $post->post_password === "";
  }

  /**
   * Get the document title based on configured source and per-post override.
   *
   * @param \WP_Post $post The WordPress post.
   * @return string The document title.
   */
  private function get_document_title(\WP_Post $post): string
  {
    // Check for per-post override.
    $override = get_post_meta($post->ID, "_wireservice_title_source", true);
    $doc = SourceOptions::get_doc_settings();
    $source = !empty($override) ? $override : $doc["title_source"];

    $title = match ($source) {
      "yoast_title" => Yoast::get_post_title($post->ID),
      "yoast_social_title" => Yoast::get_post_social_title($post->ID),
      "yoast_x_title" => Yoast::get_post_x_title($post->ID),
      "custom" => get_post_meta($post->ID, "_wireservice_custom_title", true),
      default => get_the_title($post),
    };

    return $title ?: get_the_title($post);
  }

  /**
   * Get the document description based on configured source and per-post override.
   *
   * @param \WP_Post $post The WordPress post.
   * @return string The document description.
   */
  private function get_document_description(\WP_Post $post): string
  {
    // Check for per-post override.
    $override = get_post_meta($post->ID, "_wireservice_description_source", true);
    $doc = SourceOptions::get_doc_settings();
    $source = !empty($override) ? $override : $doc["description_source"];

    $description = match ($source) {
      "yoast_description" => Yoast::get_post_description($post->ID),
      "yoast_social_description" => Yoast::get_post_social_description($post->ID),
      "yoast_x_description" => Yoast::get_post_x_description($post->ID),
      "custom" => get_post_meta($post->ID, "_wireservice_custom_description", true),
      default => get_the_excerpt($post),
    };

    return $description ?: "";
  }

  /**
   * Get the document cover image blob reference based on configured source.
   *
   * @param \WP_Post $post The WordPress post.
   * @return array|null The blob reference or null.
   */
  private function get_document_cover_image(\WP_Post $post): ?array
  {
    // Check for per-post override.
    $override = get_post_meta($post->ID, "_wireservice_image_source", true);
    $doc = SourceOptions::get_doc_settings();
    $source = !empty($override) ? $override : $doc["image_source"];

    if ($source === "none") {
      return null;
    }

    $attachment_id = match ($source) {
      "yoast_social_image" => Yoast::get_post_social_image_id($post->ID),
      "yoast_x_image" => Yoast::get_post_x_image_id($post->ID),
      "custom" => (int) get_post_meta($post->ID, "_wireservice_custom_image_id", true) ?: null,
      default => (int) get_post_thumbnail_id($post->ID) ?: null,
    };

    if (empty($attachment_id)) {
      return null;
    }

    // Get the file path and MIME type.
    $file_path = get_attached_file($attachment_id);
    $mime_type = get_post_mime_type($attachment_id);

    if (empty($file_path) || !file_exists($file_path)) {
      return null;
    }

    // Check file size (must be less than 1MB).
    $file_size = filesize($file_path);

    if ($file_size > 1000000) {
      return null;
    }

    // Upload the blob.
    $blob_response = $this->api->upload_blob($file_path, $mime_type);

    if (is_wp_error($blob_response)) {
      return null;
    }

    if (empty($blob_response["blob"])) {
      return null;
    }

    return $blob_response["blob"];
  }

  /**
   * Get the stored AT-URI for a post's document record.
   *
   * @param int $post_id The WordPress post ID.
   * @return string|null The AT-URI or null.
   */
  public function get_at_uri(int $post_id): ?string
  {
    $uri = get_post_meta($post_id, self::META_KEY_URI, true);
    return !empty($uri) ? $uri : null;
  }

  /**
   * Save the AT-URI for a post's document record.
   *
   * @param int    $post_id The WordPress post ID.
   * @param string $uri     The AT-URI.
   * @return bool
   */
  public function save_at_uri(int $post_id, string $uri): bool
  {
    return (bool) update_post_meta($post_id, self::META_KEY_URI, $uri);
  }

  /**
   * Delete the AT-URI for a post's document record.
   *
   * @param int $post_id The WordPress post ID.
   * @return bool
   */
  public function delete_at_uri(int $post_id): bool
  {
    return delete_post_meta($post_id, self::META_KEY_URI);
  }

  /**
   * Sync a WordPress post to ATProto as a document.
   *
   * @param int|\WP_Post $post The post ID or WP_Post object.
   * @return array|\WP_Error The response or error.
   */
  public function sync_to_atproto($post)
  {
    if (is_int($post)) {
      $post = get_post($post);
    }

    if (!$post || !($post instanceof \WP_Post)) {
      return new \WP_Error(
        "invalid_post",
        __("Invalid post.", "wireservice"),
      );
    }

    // Only sync published posts.
    if ($post->post_status !== "publish") {
      return new \WP_Error(
        "not_published",
        __("Post is not published.", "wireservice"),
      );
    }

    $record = $this->build_record($post);
    $existing_uri = $this->get_at_uri($post->ID);

    if ($existing_uri) {
      // Update existing record.
      $rkey = AtUri::get_rkey($existing_uri);
      $response = $this->api->put_record(self::LEXICON, $rkey, $record);
    } else {
      // Create new record.
      $response = $this->api->create_record(self::LEXICON, $record);

      if (!is_wp_error($response) && !empty($response["uri"])) {
        $this->save_at_uri($post->ID, $response["uri"]);
      }
    }

    return $response;
  }

  /**
   * Delete a document record from ATProto.
   *
   * @param int $post_id The WordPress post ID.
   * @return array|\WP_Error|null The response, error, or null if no record exists.
   */
  public function delete_from_atproto(int $post_id)
  {
    $existing_uri = $this->get_at_uri($post_id);

    if (!$existing_uri) {
      return null;
    }

    $rkey = AtUri::get_rkey($existing_uri);
    $response = $this->api->delete_record(self::LEXICON, $rkey);

    if (!is_wp_error($response)) {
      $this->delete_at_uri($post_id);
    }

    return $response;
  }

  /**
   * Check if a post should be synced to ATProto.
   *
   * @param \WP_Post $post The WordPress post.
   * @return bool
   */
  public function should_sync(\WP_Post $post): bool
  {
    // Only sync posts and pages by default.
    $allowed_types = apply_filters("wireservice_syncable_post_types", [
      "post",
      "page",
    ]);

    if (!in_array($post->post_type, $allowed_types, true)) {
      return false;
    }

    // Only sync published content.
    if ($post->post_status !== "publish") {
      return false;
    }

    // Allow filtering.
    return apply_filters("wireservice_should_sync_post", true, $post);
  }
}
