# Ezer Search

High-performance, WooCommerce-ready WordPress search plugin powered by [`loupe/loupe`](https://github.com/loupe-php/loupe) — a pure-PHP, SQLite-backed full-text search engine. No Elasticsearch, no external service, no paid infrastructure required. Multi-language support ready (WPML, Polylang, WP locale, custom).

---

## Table of Contents

- [Why Ezer Search](#why-ezer-search)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration (.env)](#configuration-env)

---

## Why Ezer Search

WordPress core search uses `LIKE '%keyword%'` queries against `wp_posts` — a full-table scan that gets progressively slower as your catalog grows.

---

## Requirements

| Requirement | Minimum |
|---|---|
| PHP | 8.3 |
| WordPress | 6.5 |
| SQLite | 3.35.0 |
| PHP extensions | `pdo_sqlite`, `intl`, `mbstring` |
| WooCommerce | Optional (auto-detected) |

---

## Installation

### From Source

```bash
# 1. Clone or copy the plugin into your WordPress plugins directory.
cd wp-content/plugins

# 2. Install PHP dependencies.
composer install --no-dev --optimize-autoloader

# 3. Copy and configure .env.
cp .env.example .env
# Edit .env — see Configuration section below.

# 4. Activate in WordPress Admin → Plugins.

# 5. Run the initial full reindex.
wp ezer-search reindex
```

### Verifying Prerequisites

```bash
php -r "echo PHP_VERSION;"                     # Must be >= 8.3
php -r "echo SQLite3::version()['versionString'];"  # Must be >= 3.35.0
php -m | grep -E "pdo_sqlite|intl|mbstring"    # All three must appear
```

---

## Configuration (.env)

Ezer Search reads **all configuration from environment variables** (`.env` file or server environment). No settings are stored in `wp_options`.

Copy `.env.example` to `.env` in your WordPress root or plugin root:

```bash
cp wp-content/plugins/ezer-search/.env.example .env
```

### Full Reference

```dotenv
# ─── Core ───────────────────────────────────────────────────────────────────

# Enable or disable Ezer Search entirely. When false, all WP_Query
# interception is bypassed and native WordPress search is used.
EZER_SEARCH_ENABLED=true

# Post types to include in the search index.
# Comma-separated. Defaults to post, page, product.
EZER_SEARCH_POST_TYPES=post,page,product

# ─── Indexing ───────────────────────────────────────────────────────────────

# Buffer post changes in an async queue (recommended).
# When false, posts are indexed synchronously in save_post — may cause
# editor slowdowns on large sites.
EZER_SEARCH_ASYNC_SYNC=true

# Number of posts per keyset batch during full reindex.
# Lower this on shared hosting with tight memory limits.
EZER_SEARCH_BATCH_SIZE=250

# Absolute path to the Loupe SQLite index directory.
# Defaults to {wp-uploads}/ezer-search/index
EZER_SEARCH_INDEX_DIR=

# ─── Search ─────────────────────────────────────────────────────────────────

# Results per page on front-end search.
EZER_SEARCH_HITS_PER_PAGE=20

# Object cache TTL in seconds for search results.
# Set to 0 to disable caching (not recommended for production).
EZER_SEARCH_CACHE_TTL=300

# Enable typo-tolerant fuzzy matching (e.g. "Espreso" matches "Espresso").
EZER_SEARCH_TYPO_TOLERANCE=true

# Wrap matched terms in <em>…</em> in titles and excerpts.
EZER_SEARCH_HIGHLIGHT_MATCHES=true

# Enable WooCommerce price/stock/rating facets in REST API responses.
EZER_SEARCH_WOOCOMMERCE_FACETS=true

# ─── Multilingual ───────────────────────────────────────────────────────────

# Disabled by default. Set to true to enable per-language Loupe indexes.
# Requires WPML, Polylang, or the ezer_search_language_provider filter.
EZER_SEARCH_MULTILINGUAL=false

# When using the WordPress locale provider (no WPML/Polylang),
# list all languages you want indexed.
EZER_SEARCH_LANGUAGES=en

# ─── Resilience ─────────────────────────────────────────────────────────────

# Seconds the circuit breaker stays open after max failures.
EZER_SEARCH_CIRCUIT_BREAKER_TTL=60

# Consecutive Loupe errors before the circuit breaker opens.
EZER_SEARCH_CIRCUIT_MAX_FAILURES=3

# ─── Premium ────────────────────────────────────────────────────────────────

# Your Ezer Search Pro license key. Required to unlock Analytics and
# license validation. Obtain at https://minimaxweb.ca/ezer-search
EZER_SEARCH_PRO_KEY=

# Days to retain raw search events before pruning.
EZER_SEARCH_ANALYTICS_RETENTION_DAYS=90

# Absolute path to the analytics SQLite database file.
# Defaults to {wp-uploads}/ezer-search/analytics.sqlite
EZER_SEARCH_ANALYTICS_DB=
```

### .env Discovery Order

The plugin searches for `.env` in this order:

1. `EZER_SEARCH_ENV_PATH` environment variable or constant
2. `{ABSPATH}/.env` (WordPress root)
3. `{plugin-dir}/.env`