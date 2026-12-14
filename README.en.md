# Yigsite

[![Release](https://img.shields.io/github/v/release/ufomail/Yigsite?color=4f46e5)](https://github.com/ufomail/Yigsite/releases)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-8.0%2B-777bb4)](https://github.com/ufomail/Yigsite)
[![Database](https://img.shields.io/badge/DB-SQLite-003b57)](https://github.com/ufomail/Yigsite)
[![Docker](https://img.shields.io/badge/Docker-ready-2496ed)](https://github.com/ufomail/Yigsite/blob/main/Dockerfile)

> One person, one website. PHP + SQLite — unzip it, run `php think run`, done.
> All data lives in a single local file: no MySQL, no Redis, no external services.

English ｜ [简体中文](README.md)

- Version: `v0.1.0`
- Runtime: PHP 8.0+ (CI on 8.1 / 8.2 / 8.3; developed on 8.4)
- Dependencies: `vendor/` is committed — **no `composer install` needed**
- License: MIT (see `LICENSE`)
- Edition: **community edition**, evolves on its own; see [`UPSTREAM.md`](UPSTREAM.md)
- Want to help: see [`CONTRIBUTING.md`](CONTRIBUTING.md)

---

## 1. What this is

A self-hosted **single-site website builder**: edit content in the admin panel, the public site is
rendered from the same data, and a REST API lets programs (or an AI agent) manage it.
Built for "one person maintaining one website" — no MySQL to install, no Redis, no npm build.

**Why not WordPress**: if all you need is your own site and you would rather not maintain a full
LAMP stack, this package runs after unzipping. The honest trade-off: it has no plugin or theme
ecosystem like WordPress.

**What it is not**: not a multi-site network manager, not a builder agency's console.
No SaaS billing, no multi-tenancy, no approval workflows.

## 2. Two ways to run it

**A. Docker**

```bash
docker compose up -d --build
# open http://localhost:8080
```

**B. Local PHP**

```bash
php think run -p 9000
# site   http://127.0.0.1:9000/
# admin  http://127.0.0.1:9000/admin/Login/index
```

## 3. Demo credentials

| Field | Value |
|---|---|
| Username | `admin` |
| Password | `demo123` |
| Behaviour | You **must change it on first sign-in** (by design, not a bug) |

After changing it you land in the admin panel, whose sidebar is grouped as
*Site & Domain / Content & Leads / System*.

## 4. Entry points

| Entry | URL | Notes |
|---|---|---|
| Home | `/` | Demo site home page |
| Content list | `/products` | List page aggregated by content type |
| Single page | `/p/{slug}` | e.g. `/p/about`, `/p/contact` |
| Admin | `/admin/Login/index` | Sites / pages / blocks / contents / menus / media / users & roles |
| API | `/api/Login/index` | REST with JWT auth |
| CLI | `php think list` | This package ships `cli:user` and `cli:role` |

## 5. What the demo site contains

A fictional brand, "Morninglight Coffee" (coffee-bean shop plus a roasting journal).
Every record is sample data and does not refer to any real company:

- **3 pages**: Home / About us / Contact us
- **13 blocks**: navigation, hero, three promises, stats, products, call-to-action, footers, etc.
- **5 content items**: 3 coffee beans (products) + 2 roasting-log posts (news)
- **3 categories**: Single-origin / Blends / Roastery log
- **9 site navigation entries** (including footer navigation)

Theme `nova`, layout `full-width`. To make it yours: edit the site record under
*Site management*, then rewrite the blocks page by page.

## 6. Where the data lives

```
database/yigsite.db      # the only data file (SQLite, 40 tables): sites/pages/blocks/contents/users
public/uploads/          # uploaded images (empty by default)
```

- **Backup**: copy the `database/` and `public/uploads/` directories
- **Migration**: copy the whole folder; no external database involved
- **Reset**: deleting `database/yigsite.db` will not bootstrap itself (there is no installer) — back it up first

## 7. File storage: local by default, object storage optional

**Default (current state of this package): local disk**

- Root: `public/uploads` (the `public` disk in `config/filesystem.php`, URL prefix `/uploads`)
- Layout: `public/uploads/site/{site-code}/{YYYYMM}/filename`; without a site it is `public/uploads/{YYYYMM}/`
- Metadata: every upload writes a row into `cd_file` (path / hash / uploader / site) for dedup and the media library

**Switch to Alibaba Cloud OSS: five changes**

1. Put the keys in the `[APP]` section of `.env` (**never** in `config/my.php` — that file is committed):

```ini
[APP]
ALI_OSS_ACCESS_KEY_ID = your-access-key-id
ALI_OSS_ACCESS_KEY_SECRET = your-access-key-secret
```

2. Enable it in `config/my.php`:

```php
'oss_status'             => true,                              // master switch
'oss_upload_type'        => 'server',                          // server upload; 'client' = browser direct upload
'oss_default_type'       => 'ali',                             // ali | qiniuyun
'ali_oss_endpoint'       => 'oss-cn-shenzhen.aliyuncs.com',    // region endpoint
'ali_oss_bucket'         => 'your-bucket',
```

3. **Make the bucket publicly readable**: object URLs are assembled as
   `https://{bucket}.{endpoint}/{objectKey}`, so a private bucket returns 403.
4. Object keys mirror the local layout: `site/{site-code}/{YYYYMM}/xxx.png`.
5. Verify: upload an image in the admin panel → the returned URL should be `https://bucket.endpoint/...`
   → the newest `cd_file.filepath` should match.

**Qiniu Cloud**: set `oss_default_type` to `qiniuyun`, fill `qny_oss_accessKey` / `qny_oss_secretKey`,
plus **`qny_oss_domain`** (Qiniu requires its own access domain).

**Two known limits**

- **No CDN / custom domain**: the Aliyun branch has no separate "public domain" setting; the URL is
  hard-built from `bucket + endpoint`.
- **No migration on switch**: enabling `oss_status` only affects new uploads; existing files under
  `public/uploads` keep serving from their original URLs.

## 8. Build with an AI agent (optional, bundled)

`aiwork/siteweb-builder/` is a **skill package for AI agents**: it documents the whole workflow
(build, redesign, publish content, tune styles) together with an API reference, block catalog and
blueprint schema, so an agent can drive this package's `/api` directly.

Division of labour: **this package provides the API** (JWT auth + blueprint endpoints);
**the skill package teaches the agent how to use it**.

Where it installs: any agent that supports a skills/plugins directory (WorkBuddy, Claude Code,
OpenCode, …) — drop the whole `aiwork/siteweb-builder/` directory in. It also reads fine as plain
documentation if you do not want to install anything.

Three steps:

1. Configure the API root and account (**password via environment variables only**, never in files):

```ini
GT_API_BASE = http://127.0.0.1:9000/api
GT_API_USER = admin
GT_API_PASS = your-password
```

2. Check connectivity: `tools/gt-api.ps1 doctor` (Windows) / `tools/gt-api.sh doctor` (macOS·Linux)
3. Point the agent at `SKILL.md` and state your request in one sentence

Full details: `aiwork/siteweb-builder/INSTALL.md`. It ships under the **same MIT license** —
the commercial delivery license and internal publishing notes are not included.

## 9. Common changes

| Goal | Where |
|---|---|
| Rename the site / edit site settings | Admin → *Site management* → select site → edit |
| Change the admin skin | `ADMIN_SKIN` in `.env` (`yig` is this package's skin; `hplus` is legacy and its files were removed) |
| Change the port | `php think run -p <port>`; for Docker edit the port mapping in `docker-compose.yml` |
| Bind a domain | Admin → *Domain binding*; point your reverse proxy at this service |
| Upload size limits | `file_size` in `config/base.php` (in MB, default 20); the API has `api_upload_max` in `config/my.php` |

## 10. Known limitations (stated honestly)

- **Single site**: one database manages one website. No multi-site network, no code generator.
- **No installer**: the demo database is bundled; deleting it will not bootstrap the app.
  Create sites from *Site management*.
- **Simplified Chinese only**: `cd_language` / `cd_ui_lang` were pruned to `zh-cn`.
- **`app/sys/config/` is configuration only** (22 enum files, no controllers or views) and is shared
  by the bundled apps.
- **The Docker image was not build-verified here** (no Docker daemon in the build environment);
  only `docker compose config` was validated.
- A few admin screens reference an internal "toolbench" that is not shipped; those branches report
  the capability as unavailable, which is expected.

## 11. License and notices

- Source code is released under **MIT**, see `LICENSE`.
- All demo data (site name, products, articles, contact details, ICP number) is fictional and for
  demonstration only.
- Third-party components (ThinkPHP, Bootstrap, Font Awesome, bootstrap-table, layui, jQuery, …)
  keep their own licenses; see `THIRD-PARTY-NOTICES.md`.
