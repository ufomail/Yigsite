# Yigsite

[![Release](https://img.shields.io/github/v/release/ufomail/Yigsite?color=4f46e5)](https://github.com/ufomail/Yigsite/releases)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-8.3%2B-777bb4)](https://github.com/ufomail/Yigsite)
[![Database](https://img.shields.io/badge/DB-SQLite-003b57)](https://github.com/ufomail/Yigsite)
[![CI](https://github.com/ufomail/Yigsite/actions/workflows/ci.yml/badge.svg)](https://github.com/ufomail/Yigsite/actions/workflows/ci.yml)

> An admin an AI can actually operate. A single-site CMS on PHP + SQLite: 43 block types with
> parameter contracts, and a whole site structure writable from one blueprint — all data in one local file.

English ｜ [简体中文](README.md)

> **Live demo** (no install, data resets daily) → <https://demo.yigsite.cn>
> **Project site** → <https://yigsite.cn> | **Repo** → <https://github.com/ufomail/Yigsite>

- Version: `v0.1.1`
- Edition: **community edition**, evolves on its own (see [`UPSTREAM.md`](UPSTREAM.md))
- Runtime: PHP 8.3+ (CI on 8.3 / 8.4; vendor is locked for 8.3)
- Dependencies: `vendor/` is committed — runs out of the box
- License: MIT
- Contributing: see [`CONTRIBUTING.md`](CONTRIBUTING.md)

---

## What it looks like

<img src="public/static/site/shots/demo-light-hero.jpg" alt="Front end: demo site hero (theme paper)" width="720">

The front end. The demo site "Morning Coffee" — every page, block and piece of content was written
through the API, not clicked together in the admin panel.

<table>
<tr>
<td width="52%"><img src="public/static/site/shots/admin-blocks.png" alt="Admin: block layout"></td>
<td width="48%"><img src="public/static/site/shots/admin-content.png" alt="Admin: content management"></td>
</tr>
<tr>
<td>Admin · block layout (43 block types; order, params and motion are all editable)</td>
<td>Admin · content (10 types, categories / SEO / scheduled publishing)</td>
</tr>
</table>

---

## 1. What this is

A self-hosted **single-site website builder**: edit content in the admin panel, the public site is
rendered from the same data, and a REST API lets programs or an AI agent drive the same site.

Built for "one person maintaining one website" — no MySQL to install, no Redis, no npm build.

**Why not WordPress**: if all you need is your own site and you would rather not maintain a full
LAMP stack, this repo runs right after cloning. The honest trade-off: it has no plugin or theme
ecosystem.

**What it is not**: not a multi-site network, not a builder agency's console. No SaaS billing,
no multi-tenancy, no approval workflows.

## 2. Run it in three minutes

```bash
git clone https://github.com/ufomail/Yigsite.git
cd Yigsite
php think run -p 9000
```

- Site: <http://127.0.0.1:9000/>
- Admin: <http://127.0.0.1:9000/admin/Login/index>
- API: <http://127.0.0.1:9000/api/Login/index>

Demo account **`admin` / `demo123`** — you must change it on first sign-in (by design).

Docker also works:

```bash
docker compose up -d --build     # → http://localhost:8080
```

## 3. Layout

```
app/
  admin/       admin panel (sites/pages/blocks/contents/menus/media/users)
  api/         REST API (JWT + blueprint import)
  siteweb/     public site renderer
  cli/         console commands (php think cli:user / cli:role)
  sys/config/  shared config enums (no controllers or views)
extend/        runtime base: models, services, config, middleware listeners
public/        entry point and assets (admin skin: public/admin/css/yig.css)
database/      the only data file, yigsite.db (demo data committed)
vendor/        dependencies committed — no composer install
aiwork/        AI build skill package (for Claude Code / WorkBuddy et al.)
check.php      zero-dependency self-check: php check.php
```

## 4. What the demo site contains

A fictional brand, "Morninglight Coffee". Every record is sample data:

- **3 pages**: Home / About us / Contact us
- **13 blocks**: nav, hero, three promises, stats, products, CTA, footers…
- **5 content items**: 3 coffee beans (products) + 2 roasting-log posts (news)
- **3 categories**: Single-origin / Blends / Roastery log
- **9 site navigation entries** (including footer)

Theme `paper`, layout `full-width`. The site-level design layer has a single text source at
`ops/demo-site.css`; after editing it run `php ops/sync-demo-site-css.php` to write the CSS back
into the database (touches only the theme and the site CSS row, never pages or content).

## 5. Where the data lives

```
database/yigsite.db      # the only data file (SQLite, 40 tables)
public/uploads/          # uploaded images (empty by default)
```

- **Backup**: copy `database/` and `public/uploads/` (in WAL mode also copy `*.db-wal` and `*.db-shm`, or stop the site first)
- **Migration**: copy the folder; no external database
- There is no installer: deleting `.db` will not bootstrap itself

### Production tip: keep the live database outside git

The committed `database/yigsite.db` is a **seed database** (`admin` / `demo123`).
If you deploy with git and `git reset --hard` on each release, the seed will overwrite your live
accounts. Move the live database out of the repo and point `.env` at it:

```ini
[DATABASE]
sqlite_path = /www/data/yigsite-main/yigsite.db   # absolute path, outside git
database    = /www/data/yigsite-main/yigsite.db
```

```bash
mkdir -p /www/data/yigsite-main
sqlite3 database/yigsite.db ".backup '/www/data/yigsite-main/yigsite.db'"
```

Then releases only touch code, never account data. (The demo site is the opposite — it is meant to reset.)

> Make the directory writable by your PHP-FPM user (`chown www:www`).

### Content and styling are separated

Site content (pages / blocks / menus / content items) and styling (site CSS) update differently:

- **Content** lives in the live database. The admin panel, the REST API and your agent all edit it —
  **do not re-apply the blueprint on every release**: `ops/apply-marketing.php` is a one-off
  "rebuild from seed" tool and would overwrite pages/blocks you edited in the admin.
- **Styling** uses `ops/site.css` as the single source; run `php ops/sync-site-css.php` on release to
  sync that one CSS row without touching content.

That is how the project site itself is deployed: pulls code + syncs CSS, and leaves pages in the live DB.

## 6. File storage: local by default, object storage optional

Defaults to `public/uploads` (the `public` disk in `config/filesystem.php`, URL prefix `/uploads`):

- Layout: `public/uploads/site/{site-code}/{YYYYMM}/filename`
- Metadata: every upload writes a row into `cd_file` (path / hash / uploader / site)

To use Alibaba Cloud OSS, change five things:

1. `[APP]` section of `.env`: `ALI_OSS_ACCESS_KEY_ID` / `ALI_OSS_ACCESS_KEY_SECRET` (**never commit keys**)
2. `config/my.php`: `oss_status=true`, `oss_upload_type=server`, `oss_default_type=ali`, `ali_oss_endpoint`, `ali_oss_bucket`
3. Make the bucket publicly readable (URLs are `https://{bucket}.{endpoint}/{key}`)
4. Object keys mirror the local layout: `site/{site-code}/{YYYYMM}/xxx.png`
5. Verify: upload an image, check the returned URL and the newest `cd_file` row

**Two limits**: there is no separate "public domain" setting for the Aliyun branch (CDN needs a code
change in `extend/utils/oss/OssService.php`), and switching only affects new uploads.

## 7. Build with an AI agent

`aiwork/siteweb-builder/` is a skill package for agents: install it into Claude Code / WorkBuddy /
OpenCode and the agent can build, redesign and publish through `/api`.

```bash
GT_API_BASE=http://127.0.0.1:9000/api
GT_API_USER=admin
GT_API_PASS=demo123

php aiwork/siteweb-builder/tools/gt-api.ps1 doctor     # Windows
bash aiwork/siteweb-builder/tools/gt-api.sh doctor     # macOS / Linux
```

Details: `aiwork/siteweb-builder/INSTALL.md`.

## 8. Development and testing

```bash
php check.php      # zero-dependency self-check: runtime shell / .env / DB / apps / autoload
```

CI runs three things (`.github/workflows/ci.yml`): full `php -l` on PHP 8.1/8.2/8.3, `check.php`,
and a smoke test hitting `/`, `/products`, `/admin/Login/index`.

Two things worth knowing before you edit:

- The admin skin is `public/admin/css/yig.css`; `ADMIN_SKIN` in `.env` selects it
- Views are ThinkPHP templates; `{extend}` layouts expand at **compile time** — after editing
  `_container.html`, clear `runtime/temp/`

## 9. FAQ

**Can I switch to MySQL?** Not recommended. The design assumes "one file, zero ops".

**Can it manage multiple sites?** No — this is the single-site edition.

**Is there a plugin market or multiple themes?** No. Blocks and CSS are open, but there is no ecosystem yet.

**Production ready?** Fine for a small-traffic site on one machine. For high write concurrency,
evaluate carefully first.

**How do I back up?** Copy `database/` and `public/uploads/`, or schedule `sqlite3 .backup`.

## 10. Contributing

Issues and PRs are welcome — read [`CONTRIBUTING.md`](CONTRIBUTING.md) first.
Please do not open a public issue for security problems.

## 11. Known limitations (stated honestly)

- **Single site**: one database manages one website
- **No installer**: the demo DB is committed; deleting it will not bootstrap the app
- **Simplified Chinese only**: `cd_language` / `cd_ui_lang` were pruned to `zh-cn`
- **The Docker image is not exercised in CI** (only `docker compose config` is validated)
- A few admin screens reference an internal "toolbench" that is not shipped; those branches report
  the capability as unavailable, which is expected

## 12. License

MIT, see [`LICENSE`](LICENSE). All demo data is fictional.
Third-party components keep their own licenses; see [`THIRD-PARTY-NOTICES.md`](THIRD-PARTY-NOTICES.md).
