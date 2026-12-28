# AGENTS.md — bx.orderdealsync

Rules and architectural approach for developing the Bitrix D7 module `bx.orderdealsync`.

## Platform

- **Strictly on-premise (box) Bitrix24** editions: «Интернет-магазин + CRM», «Корпоративный портал», «Энтерпрайз».
- PHP **8.1+** / **8.3**, Bitrix **D7** API.
- Module ID: `bx.orderdealsync`, namespace: `Bx\OrderDealSync`.
- Module partner: `dimabresky` (`https://github.com/dimabresky/bx.orderdealsync`).
- Recommended install path: `/bitrix/modules/bx.orderdealsync/` (shared `/bitrix` symlink on multi-site CRM + storefront boxes). `/local/modules/bx.orderdealsync/` is also supported.

Cloud / SaaS Bitrix24 is **out of scope**.

## Git workflow

- All work goes through **feature branches** and **Pull Requests into `dev`**.
- **Never** commit directly to `main` or `dev`.
- Use Conventional Commits (`feat:`, `fix:`, `docs:`, `test:`, …) in English.
- Before opening or updating a PR: `php -l` on all PHP files **and** automated tests must pass.

## Autoload (mandatory)

- **All module classes in `lib/` MUST be registered explicitly in `include.php` via `Bitrix\Main\Loader::registerAutoLoadClasses('bx.orderdealsync', [...])`.**
- Every new class added in future PRs must be added to that map.
- Keep `lib/` filenames lowercase (`lib/orderstate.php`, `lib/event/handlers.php`) so Linux D7 resolution stays consistent with lang files.

## Core architecture

### Mapping model

One **compact mapping table per deal pipeline** (`CATEGORY_ID`, default `0`):

| Rows (order side) | Value (deal side) |
| --- | --- |
| Order statuses (`STATUS_ID`, Bitrix TYPE=`O`) as keys `status:<CODE>` | Deal `STAGE_ID` |
| Delivery/shipment statuses (`STATUS_ID`, Bitrix TYPE=`D`) as keys `delivery_status:<CODE>` | Deal `STAGE_ID` |
| System states `PAYED=Y` (`state:PAYED_Y`), `CANCELED=Y` (`state:CANCELED_Y`) | Deal `STAGE_ID` |

System states are **not** Bitrix order statuses. They are boolean flags that 1C exchange or the admin UI can set **without** changing `STATUS_ID`. Delivery status codes can overlap with order status codes, so they use a distinct `delivery_status:` prefix. Mapping works **bidirectionally** (order → deal and deal → order).

When several order-side signals change together, priority is: `state:CANCELED_Y` → `state:PAYED_Y` → `delivery_status:<CODE>` → `status:<CODE>`.

Canonical key helpers live in `Bx\OrderDealSync\OrderState`.

### Config storage

- Current backend: `b_option` via `Bitrix\Main\Config\Option`.
- All access goes through `Bx\OrderDealSync\Config` so a later move to a `DataManager` ORM table needs **no business-logic changes**.
- Global flags: `deal_to_order_enabled`, `order_to_deal_enabled`, `logging_enabled` (no global enable checkbox).
- Per-pipeline payload: `{ enabled, mapping: { orderStateKey: dealStageId } }`.
- Sync activates per pipeline when that pipeline’s `enabled` flag is on, subject to the two direction toggles.
- Config supports injectable reader/writer for unit tests without a Bitrix runtime.

### Sync safety

- **`SyncGuard`**: re-entrancy / recursion protection while applying a sync write (order→deal must not re-enter deal→order, and vice versa).
- **No-op checks** before save: skip writes when the target already has the desired status/state/stage.
- Event handlers must bail out early when `SyncGuard::isActive()`.

### Logging

- `Bx\OrderDealSync\Logger` writes file entries **only** when `logging_enabled` is on.
- Default directory: `<DOCUMENT_ROOT>/upload/bx.orderdealsync/` (CLI / missing docroot falls back to `<sys_temp_dir>/bx.orderdealsync/`).
- Default filename is daily: `bx.orderdealsync-YYYY-MM-DD.log`.
- On first write the logger creates a deny-all `.htaccess` in the log directory if missing (never overwrites an existing one).

### Bindings

- Deal ↔ order links are resolved via `Bitrix\Crm\Binding\OrderEntityTable` (`b_crm_order_entity`, `OWNER_TYPE_ID = Deal`) in `Bx\OrderDealSync\BindingResolver`.

## Module layout

```
bx.orderdealsync/
  install/          # CModule installer, version, steps
  lang/ru/          # Russian localization
  lib/              # D7 classes, lowercase filenames (orderstate.php, config.php, …)
  lib/event/        # Event handler stubs / sync entry points (handlers.php)
  admin/            # Admin pages (wrappers installed under /bitrix/admin/)
  tests/            # CLI tests (no Bitrix runtime required for Config/OrderState)
  include.php       # Module bootstrap + explicit registerAutoLoadClasses map
  AGENTS.md         # This file
  README.md         # Human-oriented module description (RU)
```

## PR sequencing

1. **PR #1** — scaffold, installer, Config (`b_option`), OrderState, BindingResolver, Logger, SyncGuard, event stubs, tests, docs.
2. **PR #2+** — bidirectional sync service + event handlers; admin UI / options page for pipeline mappings; hardening.

## Documentation constraints

- Keep `AGENTS.md` and `README.md` **generic**.
- Do **not** include references, links, or mentions of any other projects or client sites.
