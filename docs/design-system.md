# еВход — Indigo (design system)

One brand colour, calm white surfaces on a cool grey canvas, light and dark. The system comes from the design files `evhod-tokens.css`,
`evhod-tokens.json` and `EVHOD-DESIGN-SYSTEM.md` (v1). Tokens live in `resources/css/tokens.css` (light) and `resources/css/dark.css`
(dark, re-derived, never an inversion). Components use the role names below, never raw hex values.

## Principles

1. **One accent.** Indigo is the only brand colour. Red is only for overdue, green only for "all is well", amber only for "needs attention".
2. **Hierarchy by size, not colour.** The most important figure on a screen (what is owed in all) is the biggest.
3. **Calm surfaces.** White cards with a thin border on a cool grey canvas; the sidebar is a surface too, no heavy dark blocks in light mode.
4. **Numbers are data.** Tabular figures, Bulgarian format (`10 951,70 €`, `7 %`, `10.09.2026`), right-aligned, never mixed.

## Colour

| Role (Tailwind name) | Light | Dark | Design token |
|---|---|---|---|
| `paper` (canvas) | `#F6F7FB` | `#0E1020` | bg |
| `paper-2` (cards, sidebar, fields) | `#FFFFFF` | `#161A2E` | surface |
| `paper-3` (hover, list icons, neutral pills) | `#F1F2F8` | `#1F2440` | surface2 |
| `rule` | `#E4E7EF` | `#2A3050` | border |
| `ink` / `ink-2` / `muted` | `#14172B` / `#3A4058` / `#5A6078` | `#ECEEF8` / `#C3C8E0` / `#A3A9C4` | text / text2 / textMuted |
| `accent`, `primary`, `link`, `focus` | `#4540C9` | `#8F8BF5` | accent |
| `primary-hover` | `#2F2B9E` | `#B3B0FA` | accentHover |
| `on-primary`, `accent-ink` | `#FFFFFF` | `#0E1020` | onAccent |
| `brand`, `on-brand`, `brand-hi` (the mark) | `#4540C9`, `#FFFFFF`, `#FFC56B` | the same | app icon |
| `accent-tint-1` (banners) | `#F2F2FB` | `#212440` | accentTint1 |
| `accent-tint-2` (current menu item) | `#ECECFA` | `#272A4A` | accentTint2 |
| `accent-tint` (avatars) | `#E5E4F7` | `#272A4A` | accentTint3 |
| `accent-tint-4` (banner border) | `#D2D1F2` | `#3A3C6A` | accentTint4 |
| `danger` (bars, dots) | `#C2371F` | `#F2705A` | danger |
| `error` (amounts, text, counter fill) | `#A82A14` | `#FF9B85` | dangerText |
| `success-ink` | `#05603A` | `#5FD8A8` | success |
| `warn-tint` / `warn-ink` | `#FEF0C7` / `#93370D` | `#3A2A0A` / `#FFD58A` | warningBg / warningText |

Derived by this app, not in the design files: `rule-2` (edge of a neutral button, a little darker than `rule`), `control` (the edge of a
form field, `#7C8299` light / `#6F7699` dark — it must stay 3:1 against the surface, WCAG 1.4.11, which the design's `border` colour does
not), `error-tint` and `success-tint` (10–12 % of the state colour on the surface), `field` (the surface a field sits on).
In dark mode never put white text on `#8F8BF5` (about 3:1); use `on-primary`.

## Type

Manrope (700/800, Cyrillic) for page titles and figures, Inter for everything else, JetBrains Mono (`font-mono`) for codes. Figures are
always tabular (set on `body`; `.figure` stays for explicitness).

| Role | Face | Size / weight | How |
|---|---|---|---|
| Biggest figure | Manrope | 44 / 800 | `.metric-lg` |
| Page title (h1) | Manrope | 32 / 800 | the layout's header slot |
| Figure | Manrope | 24 / 800 | `.metric-md` |
| Small figure | Manrope | 20 / 800 | `.metric-sm` |
| Card title | Manrope | 17 / 700 | `.card-title`, `Panel` (`.panel-title`) |
| Body, controls | Inter | 15 / 400–500 (buttons 600) | |
| Secondary / caption | Inter | 14 / 13 | |
| Menu group | Inter, uppercase, 0.06em | 12 / 600 | |

## Shape and depth

Radii: buttons and the menu 10 (`rounded-md`), fields 12 (`--radius-field`, applied by `forms.css`), banners 14 (`--radius-banner`),
cards 16 (`rounded-lg`), counters and bars pill. A card is a surface with a 1 px `rule` hairline and `0 1px 2px` shadow (`--shadow-panel`;
its shade `--panel-shade`, dark `rgba(0,0,0,.3)`). Shadow on cards, and on the top bar once the page scrolls under it (`--shadow-bar`: a
`rule` hairline and a soft shade, `--bar-shade`). Tailwind writes a shadow's colours into its utility, so dark.css changes the shades, not
the shadows. Every interactive element is at least 44 px tall; icons 20 (menu), 16 (arrows). Sidebar 264 px.

## Components

- **Card**: `rounded-lg bg-paper-2 shadow-panel`, padding 24 (lists: rows of 16 vertical), spacing between cards 20.
- **Buttons** (`PrimaryButton`, `SecondaryButton`, `DangerButton`, links alike): primary = accent fill; secondary = accent border and text on the
  surface (the default of `SecondaryButton` / `SecondaryLink`); neutral = grey edge (`neutral` prop, and `Pager`). 44 px, radius 10, 15 / 600.
- **Menu item**: 44 px, 20 px icon; the current one has `accent-tint-2` and accent text, no left bar. Group labels are the uppercase 12 / 600 style.
- **Counter pill**: amber when the count is above 0 and needs action, neutral at 0. Nav badge: `error` fill.
- **Banner**: `accent-tint-1`, `accent-tint-4` border, icon, one line and a secondary button. Information is not red and not beige;
  amber banners are for deadlines and missing data only.
- **Overdue bar**: 10 px pill, overdue in `danger`, the rest in `accent`; each number has a dot of the same colour and a label.
- **List of records and amounts**: name 15 / 600, a 13 px caption under it, the amount right (`.metric-sm`). The whole row is the link.

## Layout and motion

Task-focused and sign-in pages use a centred `max-w-md` column; app pages span the full content width (`max-w-7xl`). State changes take 120 ms
`ease-out`; surfaces enter in 220 ms; nothing loops. The top bar has no border: search, theme, bell and the user are bordered tiles on the canvas.

## Accessibility

Text 4.5:1 (over 24 px 3:1). Colour is never the only signal (overdue has a label and a dot). Visible focus: 2 px outline in the accent,
offset 2 px. Icon-only controls carry `aria-label`.

## Voice

Plain, polite Bulgarian in sentence case; labels are short ("Имейл", "Парола", "Запомни ме", "Вход").

## Not decided yet

Charts and long tables have no shape of their own yet (to be set with Payments or Reports); the landing page (`Welcome.vue`) still carries the
earlier direction but already runs on these tokens.
