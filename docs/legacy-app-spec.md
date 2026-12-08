# House Manager — Spec of the CURRENT application (as-is)

> Reverse-engineered from the repository on branch `master` (last commit "Update docker-compose.yml").
> Purpose: a record of what the app does today, including its gaps. The new product spec is in `02-new-app-spec.md`.

## 1. Summary

A single-tenant web app for managing residential buildings and the people living in them. An admin manages **buildings**, **properties** (apartments, garages, parking spaces), **property types**, **users** and **roles/permissions**. Residents log in to a **dashboard** showing their properties, unpaid taxes and building balance. **Signals, Campaigns and Surveys** exist only as empty placeholder pages.

The app is a work in progress: several features are stubs, and a number of bugs exist (§9).

## 2. Tech stack

| Layer | Technology |
|---|---|
| Language / framework | PHP ^8.1 (Sail image 8.2), Laravel 10 |
| Frontend bridge | Inertia.js (`inertiajs/inertia-laravel` 0.6, `@inertiajs/inertia-vue3` 0.6) |
| UI | Vue 3 (`<script setup>`), Tailwind CSS 3 + `@tailwindcss/forms` |
| Build | Vite 3 + `laravel-vite-plugin`, PostCSS/autoprefixer |
| Routing on client | Ziggy (`route()` helper in Vue) |
| Auth | Laravel Breeze scaffolding (session auth, email verification, password reset), Sanctum installed (only `/api/user`), Socialite installed but unused |
| DB | MySQL 8 (Sail), UUID primary keys everywhere |
| Other infra (docker-compose) | Redis, Meilisearch (Scout driver configured, no Scout package), Mailpit, Selenium |
| Tests | PHPUnit 9 (Breeze auth tests + one `BuildingTest`) |
| Code style | Laravel Pint |
| CI | `.github/workflows/laravel.yml` |

## 3. Domain model (all PKs are UUIDs via `HasUuids`)

| Table / Model | Columns | Notes |
|---|---|---|
| `users` | id, name, email (unique), email_verified_at, phone?, password, remember_token, timestamps, soft delete | Auth user. `phone` is not in `$fillable`. |
| `roles` | id, name (unique), description? | Not soft-deleted. |
| `role_user` | role_id, user_id, timestamps; unique pair | Pivot, no own id. |
| `role_permissions` | role_id, permission (string), timestamps; unique (role, permission) | Permissions are an enum, stored as strings. |
| `buildings` | id, name, address, description?, timestamps, soft delete | |
| `property_types` | id, name, description?, timestamps, soft delete | Seeded: Apartment, Garage, Parking space. |
| `properties` | id, type_id, building_id (FK cascade), name, description?, area? (float), timestamps, soft delete | `type_id` has no FK constraint. |
| `property_people` | id, property_id (FK cascade), name, phone?, email?, timestamps, soft delete | People living in or owning a property (contacts). |
| `property_user` | property_id, user_id, timestamps; unique pair | Links a login account to a property (the "my properties" relation). |
| `building_taxes` | id, building_id (FK cascade), type, apply_by, value (smallint), description?, timestamps | A fee definition. |
| `building_tax_property` | building_tax_id, property_id, timestamps; unique pair | Which properties a fee applies to. |
| `taxes` | id, property_id, value (unsigned float), currency, paid_on?, timestamps | An individual charge to a property. **Nothing creates these except factories/manual DB.** |
| `settings` | id, name, value | Model exists, never used. |
| `campaigns`, `surveys` | Models only (id, name, description, soft delete) | **No migrations, no UI.** |

### Enums
- `Permission`: `can-change-system-settings`, `can-manage-users-and-roles`, `can-manage-buildings-and-properties`, `can-manage-campaigns`, `can-manage-surveys`.
- `BuildingTaxType`: `full`, `split`.
- `BuildingTaxApplyBy`: `people`, `area`, `even`.

Enums are exposed to Vue as `{id, name}` objects through Eloquent custom casts (`App\Casts\*`) with translated names (`__('buildings.taxes.*')`).

### Relationships
- Building 1—N Property, Building 1—N BuildingTax
- Property N—1 Building, N—1 PropertyType, N—M User, 1—N PropertyPerson, 1—N Tax
- BuildingTax N—M Property
- User N—M Role, N—M Property
- Role 1—N RolePermission, N—M User

## 4. Authentication & authorization

- **Routes** (`routes/auth.php`, Breeze): register, login, logout, forgot/reset password, email verification (notice, verify link, resend), confirm password.
- All app routes are inside `throttle:web`, `auth`, `verified`.
- **Authorization** = permission-based RBAC:
  - A user gets permissions through roles (`User::permissions()` → roles → role_permissions).
  - Policies (`Building`, `Campaign`, `Property`, `PropertyType`, `Role`, `Survey`, `User`) each map `view/create/update/delete` to ONE permission and ignore the model instance:
    - Buildings, Properties, PropertyTypes → `can-manage-buildings-and-properties`
    - Users, Roles → `can-manage-users-and-roles`
    - Campaigns → `can-manage-campaigns`
    - Surveys → `can-manage-surveys`
  - `can-change-system-settings` is defined but not checked anywhere.
- `HandleInertiaRequests` shares `auth.user` and `auth.can` (four booleans: `manage-users-and-roles`, `manage-buildings-and-properties`, `manage-campaigns`, `manage-surveys`) plus Ziggy routes. The UI uses them to show or hide Settings menu items.
- Seeded accounts: `administrator@example.com` (role *Administrators*, all permissions), `housemanager@example.com` (role *House Managers*: campaigns + surveys), plus 10 random users.

## 5. Functionality by area

### 5.1 Dashboard (`GET /`, `DashboardController`)
For the logged-in user, shows 5 cards:
1. **My properties** — table: #, name, type, building (from `property_user`).
2. **My taxes** — unpaid taxes (`paid_on IS NULL`) across my properties: value + currency, property name.
3. **Balance** — per building (of my properties): `available` = sum of paid taxes, `unpaid` = sum of unpaid taxes, across all properties in the building.
4. **Active campaigns** — placeholder text.
5. **Active surveys** — placeholder text.

### 5.2 Top navigation
Signals, Campaigns, Surveys, Settings; user dropdown (Profile — actually posts to logout, a bug; Log out); responsive hamburger menu.

### 5.3 Signals / Campaigns / Surveys (`GET /signals`, `/campaigns`, `/surveys`)
Empty pages with a title and an icon only. In Settings, the Campaigns and Surveys lists are authorized but return an empty array. The `Settings/Surveys/List.vue` and `Settings/Campaigns/List.vue` views are stubs.

### 5.4 Settings area (`/settings/*`)
A left sidebar menu (items visible by permission) and a content panel.

| Section | Routes | Behaviour |
|---|---|---|
| **General** | `GET /settings` | Shows a currency dropdown (BGN, EUR). **Not persisted** — the form has no submit. |
| **Users** | list `GET /settings/users`; add `GET/POST /add`; edit `GET/PUT /{uuid}`; delete `DELETE /{uuid}` | List (#, name, email). Form: name, email, phone, password + confirmation (required on create, optional on edit), assign properties (multi), assign roles (multi). Delete via confirmation modal (soft delete). |
| **Roles** | same pattern | List; form with tabs General (name, description), Permissions (add/remove from the enum list), Users (add/remove). Saving replaces permissions and syncs users. |
| **Buildings** | same pattern | List (with properties and taxes); form with tabs General (name, address, description) and **Taxes** (table of fee rules: type, apply_by, value, properties, description; add/remove rows). |
| **Properties** | same pattern | List (building, type, users, people). Form with tabs General (building, type, name, area, description), People (name/phone/email rows), Pets (empty placeholder), Users (linked login accounts). |
| **Property types** | same pattern | Name + description CRUD. |
| **Campaigns / Surveys** | `GET` list only | Stubs. |

### 5.5 Validation rules (server-side)
- Building: name required ≤255; address required ≤255; description ≤255.
- Property: name required ≤255; description ≤255; `building.id` exists; `type.id` exists. (`area` is not validated.)
- PropertyType: name required, description ≤255.
- Role: name required, description ≤255, `permissions.*.id` distinct.
- User: name required; email required string (**no email format or unique validation**); phone ≤255; password required + confirmed + default rules (optional on edit); `properties.*.id` and `roles.*.id` exist.

### 5.6 Save semantics
- Building save: fill, save, **delete all taxes and recreate** them with their property attachments.
- Property save: fill, associate type/building, save, **soft-delete all people and recreate**, sync users.
- Role save: delete and recreate permissions; sync users.
- User save: fill, save, detach and re-attach properties and roles.
- All add/edit controllers follow one pattern: one method handles GET (form) and POST/PUT (save), and redirects to the list.

### 5.7 Fee ("building tax") rules — intended meaning (inferred; not computed anywhere)
- `type`: `full` (each linked property pays `value`) vs `split` (`value` is divided among linked properties).
- `apply_by`: `people` (by number of residents), `area` (by m²), `even` (equally).
- Concrete `Tax` rows are never generated from these rules.

## 6. Frontend structure
- `resources/js/Pages/**` — Inertia pages (Auth, Dashboard, Settings, Campaigns, Signals, Surveys).
- `resources/js/Components/**` — Breeze components (Button, Card, Modal, Dropdown, TextInput, SelectInput, InputLabel, InputError, TextArea, Checkbox, NavLink…).
- `resources/js/Layouts/AuthenticatedLayout.vue`, `GuestLayout.vue`; `Pages/Settings/Layout.vue` wraps all settings pages.
- The UI is English, hardcoded in the templates (no frontend i18n). Backend `lang/en` has only a few strings.
- Forms use Inertia's `useForm`; selects send whole objects (`{id, name}`); every list has Add, Edit and Remove (modal) actions.

## 7. Testing
`tests/Feature/Auth/*` (Breeze), `tests/Feature/Settings/BuildingTest.php`, a placeholder unit test. Factories exist for Building, BuildingTax, Property, PropertyPerson, PropertyType, Role, User (none for Tax).

## 8. Dev environment
Laravel Sail (`docker-compose.yml`): app (PHP 8.2), MySQL 8, Redis, Meilisearch, Mailpit, Selenium. `APP_PORT=8090`. Mail goes to Mailpit; queue `sync`; session/cache `file`.

## 9. Known gaps and bugs (to avoid repeating in the new app)

1. **No tenancy**: all users see all buildings and properties. `Property`, `Building` etc. have no owner and no per-record authorization.
2. **Passwords are not hashed** when an admin creates or edits a user (`$user->fill(password)`; there is no `hashed` cast in Laravel 10). The Breeze registration hashes correctly.
3. **User email has no format or uniqueness validation**; a duplicate hits a DB error.
4. **`DELETE /settings/roles/{id}` calls `remove`**, but the controller method is `delete` → 500 error.
5. **Money stored as floats**, and `building_taxes.value` is `smallint` (no decimals).
6. **Taxes are never generated**, never paid via the UI, and there is no payment record.
7. **`properties.type_id` and `taxes.property_id` have no FK constraints**; `roles.name` is globally unique.
8. **"Profile" menu item posts to logout.** There is no profile page.
9. **Permission labels** come from `lang/en/permissions.php`, which does not exist (the file is `actions.php` with other keys) → raw keys shown.
10. **General settings and the currency selector do nothing**; the `Setting` model's `$fillable` doesn't match its table.
11. **Delete-and-recreate children** loses IDs and history (taxes, people, permissions).
12. **Inertia pages receive full Eloquent models** (no API resources / DTOs); lists are not paginated; there is no search (Meilisearch is provisioned but unused).
13. Registration is open to anyone, and new users get no role.
14. Pets tab, Signals, Campaigns, Surveys: placeholders only.
15. Test coverage is minimal; no tests for policies or dashboard.
