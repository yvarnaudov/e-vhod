# еВход

**Безплатна система с отворен код за управление на етажна собственост в България (ЗУЕС).**
Такси, плащания, банка, общи събрания, портал за собствениците: всичко на едно място, без абонамент и без ограничения.

[English below](#for-developers-english) · Лиценз: [AGPL-3.0-or-later](LICENSE)

## Какво прави

- **Сгради и обекти.** Входове, обекти с идеални части, собственици (с дялове) и обитатели. Обектите се качват наведнъж от CSV.
- **Такси.** 7 начина на разпределение (по идеални части, по обитатели, по обект…), месечните задължения се начисляват автоматично, без грешки от закръгляне.
- **Плащания и фондове.** Разписки с пореден номер, аванси, отделни фондове за текущи разходи и ремонти, разходи с фактури и одобрение.
- **Банка.** Качвате извлечение (CSV, MT940, CAMT.053) и системата предлага кое плащане към кой обект е. Може да потвърждава сигурните съвпадения сама.
- **ePay.bg / EasyPay.** Собствениците плащат с номер на обекта, а парите отиват директно в сметката на сградата, не минават през системата.
- **Общи събрания.** Покана, кворум по идеални части, пълномощни, гласуване, автоматичен резултат и протокол в PDF.
- **Портал за собствениците и обитателите** (работи и като приложение на телефона): дължимо, точно основание за превод, съобщения, документи, сигнали за повреди със снимка, анкети.
- **Справки.** Касова книга, приходи и разходи, длъжници с давност, събираемост, годишен отчет за събранието.
- **Сигурност и лични данни.** Роли и права, двуфакторен вход и passkeys, журнал на промените, износ и анонимизиране на лични данни (GDPR).

> ⚠️ **Важно.** Правилата по ЗУЕС (кворум, срокове, текстове на покани, протоколи и разписки) са въведени по официалния текст на закона, но **все още не са проверени от юрист**. Те са настройки на всяка организация. Проверете ги, преди да разчитате на тях. Системата се предоставя „както е“, без гаранция (вижте [LICENSE](LICENSE)).

## Безплатно и отворено

Всички функции са безплатни за всички, без ограничение на сгради и потребители. Механизмът за планове остава в кода, но е изключен (`EVERYTHING_FREE=true`).

Лицензът AGPL-3.0 означава, че може свободно да ползвате, променяте и пускате системата, включително на собствен сървър. Ако я предлагате на други хора като услуга с промени, трябва да публикувате и вашите промени под същия лиценз. Така системата остава отворена за всички.

## Как да го пуснете

- **На собствен сървър:** [docs/SELF-HOSTING.md](docs/SELF-HOSTING.md) (Docker Compose, около 15 минути).
- **За разработка:** вижте [английската част](#run-locally) по-долу.

## Искате да помогнете?

Най-полезни сега са:
- **Банкови извлечения от реални банки.** Всяка банка подрежда MT940/CSV малко различно. Ако имате (анонимизиран) пример, отворете issue.
- **Тестване от домоуправители.** Кликнете през системата и кажете какво е неясно или липсва.
- **Юридически преглед** на правилата по ЗУЕС.
- **Код:** известия по SMS/Viber, парсери за банки, преводи, достъпност.

Прочетете [CONTRIBUTING.md](CONTRIBUTING.md). За проблеми със сигурността: [SECURITY.md](SECURITY.md), не публичен issue.

---

## For developers (English)

еВход is a multitenant Laravel app for managing Bulgarian condominium buildings (ЗУЕС), free and open source under the AGPL-3.0-or-later.
Full product spec: [`docs/spec.md`](docs/spec.md). Current status, decisions and next steps: [`docs/PROGRESS.md`](docs/PROGRESS.md).
The old single-tenant app this replaces is described in [`docs/legacy-app-spec.md`](docs/legacy-app-spec.md).

**Stack:** Laravel 13 · PHP 8.3+ · Inertia 2 · Vue 3 · Tailwind 4 · Vite · MySQL 8 · Redis · (optional) Meilisearch · Mailpit · Sail.
Bulgarian UI (`lang/bg`), EUR default, **UUID primary and foreign keys everywhere**.

### Multitenancy in one paragraph
A *tenant* is a management organization. Data lives in one database; every tenant-owned table has `tenant_id`, and its model
uses `App\Tenancy\BelongsToTenant` (global scope + auto-fill; throws if no tenant is set). Tenant pages live under
`/app/t/{slug}/…`; the `tenant` middleware (`IdentifyTenant`) checks membership, sets `CurrentTenant` and fills `route()`'s
`{tenant}` automatically. Permissions are per-tenant roles (`App\Enums\Permission`), exposed as Gates (`Gate::allows('buildings.manage')`)
and to Vue as `$page.props.auth.can`. Foreign tenants' UUIDs always return 404.

**Active building.** An organization can manage several buildings, so staff always work in exactly one: the sidebar has a building switcher under
the organization name, and there is no "all buildings" choice. Until they pick another, the first building of the list is active. The choice (kept in the session,
one per organization) narrows every list through the same global scopes that limit members to some buildings (`BuildingAccess::focusOn()`, set in `IdentifyTenant`),
so no controller filters by building itself. It is a view filter, not a permission: `isRestricted()` (authorization) never sees it, so organization-wide pages stay open.
The pages that manage the buildings themselves (`any-building` middleware) are not narrowed. Owners and residents are not affected.
`REQUIRE_ACTIVE_BUILDING=false` (phpunit.xml) switches the automatic choice off for the older tests whose fixtures use several buildings at once.

**Plans.** `App\Entitlements\Entitlements` is the single "may this tenant do X?" check (plans *Безплатен* / *Платен* plus per-tenant overrides in `/app/admin`).
With `EVERYTHING_FREE=true` (the default, `config/plans.php`) every feature is on and every limit off for everyone. The tests run with it off so the plan rules stay covered.

### Run locally
```bash
cp .env.example .env
composer install && npm install
./vendor/bin/sail up -d
./vendor/bin/sail artisan key:generate
./vendor/bin/sail artisan migrate --seed   # demo data, see below
npm run dev            # or: npm run build
```
App: `APP_URL` from `.env` (or http://localhost:8076) · Mail UI: http://localhost:8025

No local PHP? Run artisan through Docker, e.g. `docker run --rm -u $(id -u):$(id -g) -v "$PWD":/app -w /app composer:latest php artisan test`.

### Demo data
```bash
./vendor/bin/sail artisan db:seed            # or: migrate:fresh --seed (wipes the database)
```
Creates two organizations (non-production only; `DemoSeeder` refuses to run in production). All passwords: `evhod-demo-2026`.

| Email | Who |
|---|---|
| `admin@example.com` | Администратор of **Домоуправление Витоша** (Блок 12 with 3 entrances / 42 units, Къща Опълченска 5) |
| `manager@example.com` | Домоуправител of Витоша **and** Касиер of Малък блок ЕС (shows the organization switcher) |
| `cashier@example.com`, `board@example.com` | Касиер / Управителен съвет of Витоша (limited rights) |
| `owner@example.com` | Собственик (portal role) of Витоша: owns Апартамент 1 вх. А + a garage |
| `resident@example.com` | Обитател (portal role), lives in that apartment |
| `free@example.com` | Администратор of **Малък блок ЕС** (on the *Безплатен* plan; its limits apply only with `EVERYTHING_FREE=false`) |
| `platform@example.com` | Super-admin → `/app/admin` |

### Tests & style
```bash
./vendor/bin/sail artisan test      # SQLite in-memory by default; CI runs on MySQL 8
./vendor/bin/pint
npm run e2e                         # Playwright smoke tests (starts its own seeded app)
```
`tests/Feature/Tenancy/*` must stay green: they prove tenants cannot see each other's data.
`tests/TestCase.php` fails any test in which the app reported an unexpected exception (a controller 500 would otherwise slip
through assertions like `assertSessionHasNoErrors()`). Assert `assertRedirect()` for successful form posts.

### Conventions
- New tenant-owned model ⇒ `tenant_id` column + `use BelongsToTenant` (a test fails otherwise) + a cross-tenant test.
- Gate optional functionality through `App\Entitlements\Entitlements` (never check the plan name); new keys go in `Entitlement`.
- Money = integer minor units + currency; never floats. Never delete-and-recreate children.
- UI strings: PHP lang files for server messages, `lang/bg/ui.php` + `t('key')` in Vue.
- Controllers are thin resource controllers; validation in FormRequests; Inertia props via API Resources.

### URLs
`/` is the public landing page (members are sent on into the app). The system itself, sign-in and sign-up included, lives behind `/app`:
`/app/login`, `/app/register`, `/app/invitations/{token}`, `/app/privacy`, `/app/profile`, `/app/tenants`, `/app/admin`, `/app/t/{slug}/…`.
`/manifest.webmanifest`, `/sw.js` and `/up` stay at the root.

### Deploying
Docker Compose on your own server, backups and updates: [docs/SELF-HOSTING.md](docs/SELF-HOSTING.md).

### License
Copyright © 2026 the еВход contributors. Licensed under the [GNU Affero General Public License v3.0 or later](LICENSE).
