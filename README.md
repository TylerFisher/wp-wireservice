# Wireservice

A WordPress plugin that publishes your posts and pages to the [AT Protocol](https://atproto.com) using the [standard.site](https://standard.site) lexicons (`site.standard.publication` and `site.standard.document`).

## Scope

Wireservice is deliberately small. It only publishes your site and posts as standard.site records on your own PDS.

- No cross-posting to Bluesky posts.
- No replies, likes, or reposts coming back as comments.
- No handle or identity management.

If you want the full Bluesky integration (cross-posting, comment sync, domain handles), use [ATmosphere](https://wordpress.org/plugins/atmosphere/) instead. Wireservice is for sites that only want their writing in the AT Protocol network as standard.site documents, with nothing else to configure or moderate.

## Requirements

- PHP 8.3+
- WordPress 6.4+
- Composer

## Dev Installation

1. Clone or download this repository into your `wp-content/plugins/` directory.
2. Install dependencies:
   ```bash
   composer install
   ```
3. Activate the plugin in WordPress under **Plugins**.

## Setup

1. Go to **Settings > Wireservice**.
2. Enter your handle and connect your AT Protocol account.
3. Configure your **Publication** settings (name, description, icon, theme colors) and sync to AT Protocol.
4. Enable **Document** syncing and configure how post titles, descriptions, and cover images are sourced.

## How It Works

### Publication

Your WordPress site is represented as a `site.standard.publication` record on AT Protocol. The plugin syncs site-level metadata including:

- **Name** &mdash; from WordPress site title, Yoast SEO, or a custom value
- **Description** &mdash; from WordPress tagline, Yoast SEO, or a custom value
- **Icon** &mdash; from WordPress site icon or a custom upload
- **Theme colors** &mdash; background, foreground, accent, and accent foreground. NOTE: these are used by other ATProto platforms to style your content, not on your WordPress site.
- **Discoverability** &mdash; opt in or out of discovery feeds. NOTE: these are used by other ATProto platforms to show your publication in algorithmic feeds, not on your WordPress site.

The plugin also serves a `.well-known/site.standard.publication` endpoint that returns the AT-URI of your publication record.

### Documents

When document syncing is enabled, published posts and pages are automatically synced as `site.standard.document` records. Each document includes:

- Title and description (configurable source)
- Cover image (featured image, Yoast SEO image, or custom)
- Publication date and last-updated date
- Relative path (permalink)
- Tags and categories
- Optionally, the full post content: plain text in `textContent`, and formatted content in `content` as HTML (`org.wordpress.html`) or Markdown (`at.markpub.markdown`)

Documents are created on publish, updated on edit, and deleted when a post is trashed, deleted, or unpublished.

A `<link rel="site.standard.document">` tag is added to the `<head>` of each synced post for verification.

Content is rendered the way a logged-out visitor sees it, so anything a membership or paywall plugin hides from visitors is left out. Password-protected posts never include their content. HTML longer than the lexicon's 100,000-character limit is left out of `content`; `textContent` is still included.

### Per-Post Overrides

A **Wireservice** meta box appears on the post editor, allowing per-post overrides for:

- Title source
- Description source
- Cover image source
- Whether to include full content

## Yoast SEO Integration

When Yoast SEO is active, additional source options become available for both publication and document settings:

- **Publication**: Yoast organization name, website name, homepage meta description
- **Documents**: Yoast SEO title, social title, X title, meta description, social description, X description, social image, X image

## Signing In

Wireservice signs in directly with your account's own authorization server using AT Protocol OAuth (PAR, PKCE, DPoP, and `private_key_jwt` client authentication). No third-party service sits in between, and tokens are stored encrypted on your site.

Your account's server must be able to reach your site over HTTPS. It loads the client metadata document at `/wp-json/wireservice/v1/client-metadata`, which is also the OAuth `client_id`. A firewall, bot protection, or a plugin that restricts the REST API can block it.

Sites connected through the AIP service in earlier versions need to connect once more after updating. **Tools > Site Health** reports the state of the connection, including failed or overdue login renewals.

## Filters

```php
// Customize which post types are synced (default: post, page)
add_filter('wireservice_syncable_post_types', function ($types) {
    $types[] = 'custom_post_type';
    return $types;
});

// Control whether a specific post should sync
add_filter('wireservice_should_sync_post', function ($should_sync, $post) {
    return $should_sync;
}, 10, 2);
```

## License

[AGPL 3.0](LICENSE.md)
