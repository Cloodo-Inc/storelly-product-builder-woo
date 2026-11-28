# QIT pre-check — Storelly Product Builder for WooCommerce (2026-11-27)

Branch `agent/stl-woo-qit-20261127`, base `main` @ `fb9b435` (1.9.1). Version **not** bumped
(header `Version` = `SPBWC_PB_VERSION` = readme `Stable tag` = 1.9.1). Nothing pushed, tagged or uploaded.

## Environment / tool versions

| Tool | Version |
|---|---|
| PHP | 8.3.35 (CLI) |
| PHP_CodeSniffer / WPCS | 3.13.6 / 3.4.1 |
| PHPCompatibilityWP / PHPCompatibility | 2.1.8 / 9.3.5 (`testVersion 7.4-`) |
| semgrep | 1.187.0, registry ruleset `p/php` (`p/wordpress` does not exist in the registry) |
| Throwaway WP | WordPress 7.1.5 (latest stable per api.wordpress.org) on SQLite (sqlite-database-integration 3.1.3), WP-CLI 2.12.0 |
| WooCommerce | 11.3.1, HPOS on (`woocommerce_custom_orders_table_enabled = yes`) |
| Plugin Check | 2.2.0, run on the release build (`.distignore` applied) |

phpcs ruleset (QIT-like): `WordPress.Security`, `WordPress.DB.PreparedSQL`, `WordPress.DB.PreparedSQLPlaceholders`,
`WordPress.DB.DirectDatabaseQuery`, `WordPress.WP.I18n` (text domain `storelly-product-builder-for-woocommerce`),
`wc_clean` as a custom sanitiser; `vendor/`, `tools/`, `tests/`, `docs/` excluded (none of them ship).

## Counts (ERROR / WARNING)

| Check | `main` (before) | Branch HEAD (after) |
|---|---|---|
| 1. phpcs WordPress security/DB/i18n | 104 / 24 | **0 / 0** |
| 2. PHPCompatibilityWP 7.4- | 0 / 0 | **0 / 0** |
| 3. Plugin Check (default and `--include-experimental`) | 0 / 240 | **0 / 0** |
| 4. semgrep `p/php` | 30 / 4 | **0 / 0** |

Breakdown before, phpcs: NonceVerification 51, ValidatedSanitizedInput 44, PreparedSQL 23, DirectDatabaseQuery 8,
SafeRedirect 2. The 240 Plugin Check warnings cover the same items plus PrefixAllGlobals (74),
UnescapedDBParameter (22), SlowDBQuery meta_key/meta_value/tax_query (7), error_log (3), discouraged functions (4),
`mismatched_plugin_name` (1). semgrep before: echoed-request 28, tainted-filename 3, tainted-sql-string 2, tainted-callable 1.

QIT-only rules, checked by hand: `wp-user-query-email-leak` is fixed (see 3 below). The one remaining
`new WP_User_Query` (`SPBWC_Company::get_members()`) takes only an `absint` company ID, no search input. No
`var_dump`/`print_r` are left in shipped code (`xss.direct-reflected`).

## Real fixes (security first)

1. **CSRF on export file download/delete** (`class-global-import.php`): the `admin_init` handler ran download/delete
   over GET without a nonce. It now calls `check_admin_referer( 'spbwc_export_file' )`, the generated `download_url`
   carries the nonce, and the redirect uses `wp_safe_redirect()`.
2. **SQL**: custom-table queries no longer interpolate the table name. They use `%i` (needs WP 6.2, which matches
   "Requires at least"). The email-log list/count, onboarding count, Overview list, template-library schema
   check, media-group backfill and legacy exporter lookup now go through `prepare()`. The email-log `LIMIT/OFFSET` are bound.
3. **User enumeration** (`class-b2b-admin.php`, B2B "upgrade a customer" picker): the search term no longer goes to
   `WP_User_Query 'search'`. IDs come from a prepared `LIKE` with `esc_like`, then `get_users( include )`. The
   nonce and capability checks are unchanged.
4. **Input handling**: `wp_unslash()` before sanitising on every global-import AJAX read; numeric B2B fields are
   sanitised before the float cast; welcome-wizard sample slugs use `sanitize_key`; template `force` flag and
   `CONTENT_LENGTH` are sanitised; custom-order download-all guards the missing index.
5. **PHP warnings found in the smoke run**: an undefined `$pcpb_field_sanitized` on the builder re-render after
   add-to-cart (bug already on `main`), unguarded sub-attribute/folder keys in cart/order meta, false-to-array on
   Settings, and `array_sum()` on status labels on Overview.
   Commit `217c400` (Settings/Overview) may duplicate `release/1.9.2-prep`. Drop it when cherry-picking if it does.
6. **Readme**: the title now equals the plugin header name. The Changelog is down to 2,426 chars (1.7.2–1.9.1);
   1.7.1 and older moved verbatim to `changelog.txt`.

## Justified suppressions (no remaining warnings, but 92 `phpcs:ignore/disable` + 32 `nosemgrep` added)

Each one has a one-line reason inline:
- **Nonce**: a dispatcher that only checks whether a field is present, where the handler it calls verifies the
  nonce and capability. I checked every handler: B2B team/procurement/account, saved designs, visual builder,
  quote bucket `verify()`, seed wizard and cloud connect `guard()`. Team invites and cloud activation use a
  single-use token instead of a nonce.
- **DirectDatabaseQuery**: the plugin's own tables, advisory locks, live balances.
- **semgrep echoed-request**: output is already escaped (`esc_url`/`esc_html`/`wp_kses_post`).
- **semgrep tainted-filename**: path segments validated by regex or `sanitize_file_name` + `basename`.
- **IN-list SQL**: the interpolated part is a string of `%d` placeholders only.
- **PrefixAllGlobals**: file-level ignore on views/templates that are included inside methods (their variables are
  function-local or passed in). Public hooks, options and classes were not renamed.

## Smoke test (throwaway WP, debug.log on)

Plugin active. All 18 Storelly admin pages, plus VB create, builder new/search, the HPOS order list, an HPOS order
edit screen and a product edit screen: HTTP 200, no notices or fatals in the HTML. Product page renders the
builder → add to cart → Store API checkout (COD) → order created, status processing. **debug.log: 0 plugin
entries.** The only remaining entry is WooCommerce core's HPOS months-filter `UNION` query, which the SQLite
driver can't parse. That's a test-environment artefact, not the plugin.

## Not run / notes

- No MySQL server and no Docker on this runner, so the smoke ran on SQLite, not MySQL. The real QIT cloud run
  (E2E, activation, API) was not available.
- `tests/test-save-design-auth.php` and `tools/_test-*.php` need a full WP test bootstrap; not run. No test changes needed.
- readme "Tested up to: 7.2" was left as is (set on 26/11 after testing 7.2-RC1). The latest stable is 7.1.5.
  Plugin Check doesn't flag it, but if 7.2 isn't out by the 1.9.2 release, set it back to 7.1.
- Not fixed, because it would change behaviour: the Overview "orders" total counts `wp_posts` `shop_order` rows,
  so it shows 0 on HPOS-only stores. Suggested follow-up: use `wc_get_orders( [ 'return' => 'ids', 'limit' => -1 ] )`
  or the HPOS count API.
