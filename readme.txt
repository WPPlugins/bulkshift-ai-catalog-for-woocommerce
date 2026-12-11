=== BulkShift AI Catalog for WooCommerce ===
Contributors: codeclove
Tags: woocommerce, catalog, ai, alt text, accessibility
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Audit WooCommerce catalog copy, GTINs, and store image alt text, preview AI diffs via WordPress Connectors (BYOK), and roll back in 1 click.

== Description ==

**BulkShift AI Catalog for WooCommerce** helps store owners audit product catalog readiness and store imagery locally, review AI enrichment proposals side-by-side before saving, and undo any applied batch in one click.

Instead of blindly overwriting product fields or attachments on upload via proprietary credit subscriptions, BulkShift keeps store data under your control with local readiness scoring, WordPress 7.0+ native **WP AI Client / Connectors (BYOK)**, and **WordPress Abilities API** integration.

= Key Features =

* **WooCommerce Catalog Readiness Audit**: Runs locally against your store database (zero external API calls) to detect missing product short descriptions, missing featured image alt text, and missing GTIN/unique identifiers with full High-Performance Order Storage (HPOS) compatibility.
* **Store Media Library Readiness Audit**: Scans product and Media Library images locally to flag missing alt text, weak camera filename placeholders (`IMG_1234`, `.jpg` extensions), and overly long descriptions, with one-click filename-to-alt cleanup.
* **Zero-Markup BYOK via WordPress Connectors**: Routes AI proposal generation through WordPress Core `wp_ai_client_prompt()` and **Settings -> Connectors** so you use your own OpenAI, Anthropic, Google Gemini, or local provider keys with zero plugin markup.
* **Side-by-Side Diff Preview & Inline Editing**: Edit short descriptions, alt text, titles, or captions directly inline or tweak AI proposals before anything is saved.
* **Lossless 1-Click Batch Rollback**: Every applied batch stores exact before/after field values in a dedicated snapshot table (`wp_bulkshift_ai_snapshots`) so you can revert changes safely.
* **WordPress Abilities API Ready**: Exposes `bulkshift-ai/*` abilities for MCP and store automation workflows.

= Development & Source Code =

All PHP, JavaScript, and CSS files shipped in BulkShift AI Catalog for WooCommerce are provided in unminified, human-readable source form.

== Privacy & External Services ==

BulkShift AI Catalog for WooCommerce does **not** transmit data to CodeClove servers and collects no analytics or telemetry.

Local readiness auditing, filtering, inline editing, and snapshot rollbacks run entirely inside your WordPress database without making external network requests.

External API calls occur **only** when an authorized user explicitly clicks **Generate AI Proposals** (or invokes the `/bulkshift-ai/v1/preview` REST endpoint or `bulkshift-ai/preview-enrichment` ability). Requests are routed through WordPress Core's `wp_ai_client_prompt()` API to whichever AI provider connector you configured under **Settings -> Connectors**:

* **For Media Library proposals**, the plugin transmits: the selected image file bytes, filename, attachment title, attached post/product title (when attached), related WooCommerce product SKU (when attached to a product), configured brand tone, and optional language hint.
* **For WooCommerce product proposals**, the plugin transmits: WooCommerce product name, SKU, categories, price, existing short and full descriptions, featured image file bytes (when set), configured brand tone, and optional language hint.

Depending on which provider you configure under **Settings -> Connectors**, your data is governed by that provider's terms and privacy policy:

* **OpenAI**: [Services Agreement](https://openai.com/policies/services-agreement/), [Terms of Use](https://openai.com/policies/terms-of-use/), and [Privacy Policy](https://openai.com/policies/privacy-policy/)
* **Anthropic (Claude)**: [Commercial Terms of Service](https://www.anthropic.com/legal/commercial-terms) and [Privacy Policy](https://www.anthropic.com/legal/privacy)
* **Google Gemini API**: [Gemini API Terms of Service](https://ai.google.dev/terms) and [Google Privacy Policy](https://policies.google.com/privacy)

You may also configure a self-hosted or local AI connector if supported by your WordPress Connectors setup.

== Installation ==

1. Ensure WooCommerce is installed and active on your WordPress 7.0+ site.
2. Upload the `bulkshift-ai-catalog-for-woocommerce` folder to `/wp-content/plugins/`.
3. Activate **BulkShift AI Catalog for WooCommerce** via **Plugins -> Installed Plugins**.
4. Configure an AI provider under **Settings -> Connectors** (for example, Anthropic, OpenAI, Google Gemini, or a local provider).
5. Open **BulkShift AI** in the WordPress admin menu to audit and enrich your WooCommerce catalog and store Media Library.

== Frequently Asked Questions ==

= Does this plugin require a separate account or credit subscription? =

No. BulkShift AI Catalog for WooCommerce uses WordPress 7.0+ native **WP AI Client** and **Settings -> Connectors** (Bring Your Own Key). You connect your own OpenAI, Anthropic, Google Gemini, or local provider credentials directly inside WordPress with zero plugin markup.

= Does auditing my Media Library or WooCommerce products send data externally? =

No. Readiness scanning, filtering, inline editing, and filename-to-alt filling run locally against your WordPress database. Data is sent to your chosen AI connector only when you click **Generate AI Proposals**.

= Will AI proposals overwrite my content automatically? =

No. Proposals appear in an editable diff preview first, and nothing is written to your Media Library or WooCommerce products until you review and click **Approve & Apply Selected**.

= Can I undo applied changes? =

Yes. Every applied batch stores exact before/after field values in the **Rollback History** tab so you can restore the original state in one click.

= Does it require WooCommerce and support HPOS? =

Yes. WooCommerce is required (`Requires Plugins: woocommerce`), and High-Performance Order Storage (HPOS) is supported out of the box alongside store Media Library alt-text auditing and enrichment.

== Screenshots ==

1. WooCommerce catalog and store Media Library readiness KPI cards paired with the Audit & Diff Batch Fixer table.
2. Rollback History table showing applied batches and 1-click Undo Batch snapshot restoration.
3. AI Generation & Safety Settings for max alt text length, brand voice, language hint, model fallback order, decorative image handling, and uninstall cleanup.

== Changelog ==

= 1.0.0 =
* Initial release with WooCommerce catalog and Media Library readiness audits, WP AI Client side-by-side diff previews, snapshot rollback log, Settings API configuration, REST endpoints, and WordPress Abilities API integration.
