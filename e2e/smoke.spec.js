import { expect, test } from '@playwright/test';
import { login, navigationLinks, watchErrors } from './helpers.js';

// Demo data: organisation "vitosha", building "Блок 12" (42 units) and "Къща Опълченска 5". Every account's password is "evhod-demo-2026" (DemoSeeder::PASSWORD).
const slug = 'vitosha';

test.describe.configure({ mode: 'serial' });

test('the administrator signs in and every page of the menu opens without errors', async ({ page }) => {
    test.setTimeout(120_000); // ~25 pages, the first ones cold
    const watch = watchErrors(page);
    await login(page, 'admin@example.com');
    await expect(page.getByRole('heading', { name: /Добре дошли/ })).toBeVisible();

    const links = await navigationLinks(page);
    expect(links.length).toBeGreaterThan(15); // the whole staff menu, not an empty nav

    for (const path of links) {
        const response = await page.goto(path);
        expect(response?.status(), path).toBe(200);
        await page.waitForLoadState('networkidle');
        await expect(page.locator('nav').first(), path).toBeVisible(); // the layout rendered
    }

    watch.assertClean();
});

test('staff always work in one building: the first one is selected, and switching narrows every list to the other', async ({ page }) => {
    const watch = watchErrors(page);
    await login(page, 'admin@example.com');
    await page.goto(`/app/t/${slug}/charges`);

    const trigger = page.locator('button[aria-controls="building-panel"]');
    const panel = page.locator('#building-panel');
    const switchTo = async (name) => {
        await trigger.click();
        await Promise.all([page.waitForResponse((r) => r.url().includes('/active-building') && r.request().method() === 'POST'), panel.getByRole('button', { name: new RegExp(`^${name}`) }).click()]);
    };

    await expect(trigger).toContainText('Блок 12'); // the first of the list is already selected
    await trigger.click();
    await expect(panel).toContainText('Къща Опълченска 5');
    await expect(panel).not.toContainText('Всички сгради'); // there is no "all buildings"
    await page.keyboard.press('Escape');
    await expect(panel).toBeHidden();

    await expect(page.locator('select[aria-label="Сграда"]')).toHaveCount(0); // the list does not ask for a building again
    await expect(page.locator('thead')).not.toContainText('Сграда'); // and has no building column: every row is in the active building
    const rows = () => page.locator('tbody tr').allInnerTexts();
    const first = await rows();
    expect(first.length).toBeGreaterThan(0);

    await switchTo('Къща Опълченска 5');
    await expect(trigger).toContainText('Къща Опълченска 5');
    await expect.poll(async () => (await rows()).join('|')).not.toBe(first.join('|')); // the list is the other building's now

    await page.goto(`/app/t/${slug}/payments`);
    await expect(trigger).toContainText('Къща Опълченска 5'); // the choice follows the member to every page
    await expect(page.locator('select[aria-label="Всички сгради"]')).toHaveCount(0);

    await page.goto(`/app/t/${slug}/members`);
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible(); // organization-wide pages stay open

    await switchTo('Блок 12');
    await page.goto(`/app/t/${slug}/charges`);
    await expect(trigger).toContainText('Блок 12');
    await expect.poll(async () => (await rows()).join('|')).toBe(first.join('|')); // back to the first building's list

    watch.assertClean();
});

test('recording a payment issues a receipt', async ({ page }) => {
    const watch = watchErrors(page);
    await login(page, 'admin@example.com');
    await page.goto(`/app/t/${slug}/payments/create`);

    await page.getByLabel('Обект', { exact: true }).fill('Апартамент 7 (вх. А)');
    await page.getByLabel('Сума', { exact: true }).fill('20');
    await page.getByRole('button', { name: 'Запиши плащане' }).click();

    await expect(page).toHaveTitle(/Разписка \d{4}-\d{6}/);
    watch.assertClean();
});

test('a campaign shows its progress and launching a new one distributes the exact total', async ({ page }) => {
    const watch = watchErrors(page);
    await login(page, 'admin@example.com');
    await page.goto(`/app/t/${slug}/campaigns`);
    await page.getByRole('link', { name: 'Ремонт на покрива' }).click();
    await expect(page).toHaveURL(/\/campaigns\/[0-9a-f-]{36}$/);
    await expect(page.getByRole('heading', { name: 'Събираемост' })).toBeVisible();
    await expect(page.getByText('12 000,00 €').first()).toBeVisible();

    await page.goto(`/app/t/${slug}/campaigns`);
    await page.getByRole('link', { name: 'Нов домофон' }).click();
    await expect(page).toHaveURL(/\/campaigns\/[0-9a-f-]{36}$/);
    await page.getByRole('button', { name: 'Стартирай кампанията' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Стартирай кампанията' }).click(); // the confirmation
    await expect(page.getByText('1 800,00 €').first()).toBeVisible(); // the demo draft's target, now charged to the units
    await expect(page.getByText('Събира се')).toBeVisible();

    watch.assertClean();
});

test('search finds a person with the units they own', async ({ page }) => {
    const watch = watchErrors(page);
    await login(page, 'admin@example.com');
    await page.locator('input[type=search]').first().fill('Георгиев');
    await page.keyboard.press('Enter');

    await expect(page).toHaveURL(/\/search\?q=/);
    await expect(page.getByRole('heading', { name: 'Лица' })).toBeVisible();
    await expect(page.getByRole('link', { name: /Апартамент/ }).first()).toBeVisible();
    watch.assertClean();
});

test('an owner sees the payment instructions in the portal on a phone and nothing of the back office', async ({ browser }) => {
    const context = await browser.newContext({ viewport: { width: 390, height: 844 }, locale: 'bg-BG' });
    const page = await context.newPage();
    const watch = watchErrors(page);

    await login(page, 'owner@example.com');
    await expect(page).toHaveURL(new RegExp(`/app/t/${slug}/portal`));
    await page.getByText('Как да платите').first().click(); // folded while there are several units
    await expect(page.getByText(/BG47 DSKB/).first()).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Извънредни вноски' })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Ремонт на покрива' })).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), 'no sideways scrolling').toBe(true);

    expect((await page.request.get(`/app/t/${slug}/payments`)).status()).toBe(403);
    expect((await page.request.get(`/app/t/${slug}/members`)).status()).toBe(403);

    watch.assertClean();
    await context.close();
});

test('a member limited to one building sees only that building', async ({ page, browser }) => {
    // The administrator limits the cashier to "Блок 12" …
    await login(page, 'admin@example.com');
    await page.goto(`/app/t/${slug}/members`);
    const row = page.locator('tbody tr', { hasText: 'cashier@example.com' });
    await row.getByRole('button').first().click(); // the name opens the member's panel
    const panel = page.getByRole('dialog');
    await panel.getByLabel('Само избрани сгради').check();
    await panel.getByLabel('Блок 12').check();
    await panel.getByRole('button', { name: 'Запази' }).click();
    await expect(panel).toBeHidden();
    await expect(row.getByText('Блок 12')).toBeVisible();

    // … who then no longer sees the other one anywhere.
    const context = await browser.newContext();
    const cashier = await context.newPage();
    const watch = watchErrors(cashier);
    await login(cashier, 'cashier@example.com');
    await cashier.goto(`/app/t/${slug}`);
    await expect(cashier.getByText('Блок 12').first()).toBeVisible();
    await expect(cashier.getByText('Опълченска')).toHaveCount(0);
    expect((await cashier.request.get(`/app/t/${slug}/members`)).status()).toBe(403);

    watch.assertClean();
    await context.close();
});

test('the bell shows a notification and opening it marks it read', async ({ page }) => {
    const watch = watchErrors(page);
    // The earlier payment of 20 € was for an apartment whose owner has no account; the portal owner's unit gets one now.
    await login(page, 'admin@example.com');
    await page.goto(`/app/t/${slug}/payments/create`);
    await page.getByLabel('Обект', { exact: true }).fill('Апартамент 1 (вх. А)');
    await page.getByLabel('Сума', { exact: true }).fill('5');
    await page.getByRole('button', { name: 'Запиши плащане' }).click();
    await expect(page).toHaveTitle(/Разписка/);

    const ownerPage = await (await page.context().browser().newContext()).newPage();
    await login(ownerPage, 'owner@example.com');
    await ownerPage.goto(`/app/t/${slug}/notifications`);
    await expect(ownerPage.getByText(/Получено плащане: 5,00 €/)).toBeVisible();
    await ownerPage.getByText(/Получено плащане: 5,00 €/).click();
    await expect(ownerPage).toHaveURL(/\/portal\/payments\/.+\/receipt/);

    watch.assertClean();
});

test('a page reflects an action at once, without a reload (expense approval)', async ({ page }) => {
    const watch = watchErrors(page);
    await login(page, 'admin@example.com');
    await page.goto(`/app/t/${slug}/expenses`);

    await page.getByRole('row', { name: /Чака одобрение/ }).first().getByRole('link').first().click();
    await expect(page).toHaveURL(/\/expenses\/[0-9a-f-]{36}$/);
    await expect(page.getByRole('heading', { level: 1 })).toContainText('Чака одобрение');

    await page.getByRole('button', { name: 'Одобри' }).click();
    await expect(page.getByRole('heading', { level: 1 })).toContainText('Одобрен');
    await expect(page.getByRole('button', { name: 'Одобри' })).toHaveCount(0);

    watch.assertClean();
});

test('sign-up needs the privacy notice acknowledged, and staff tables use Bulgarian dates and numbers', async ({ page }) => {
    const watch = watchErrors(page);
    await page.goto('/app/register');
    await page.getByLabel('Име на организацията').fill('Нова организация');
    await page.getByLabel('Вашето име').fill('Тест Потребител');
    await page.getByLabel('Имейл').fill('nov@example.com');
    await page.getByLabel('Парола', { exact: true }).fill('password1');
    await page.getByLabel('Потвърдете паролата').fill('password1');
    await page.getByRole('button', { name: 'Регистрация' }).click();
    await expect(page).toHaveURL(/\/register/); // the browser blocks the empty checkbox

    await page.getByRole('checkbox').check();
    await page.getByRole('button', { name: 'Регистрация' }).click();
    await page.waitForURL(/\/verify-email/); // the account exists; e-mail verification comes next

    await page.context().clearCookies();
    await login(page, 'admin@example.com');
    await page.goto(`/app/t/${slug}/payments`);
    await expect(page.locator('tbody tr').first()).toContainText(/\d{2}\.\d{2}\.\d{4}/);
    await page.goto(`/app/t/${slug}/units`);
    await expect(page.locator('tbody tr').first()).toContainText(/\d,\d{2}/); // area in Bulgarian notation
    watch.assertClean();
});

test('an owner asks for their data to be erased and the administrator sees and answers the request', async ({ browser, page }) => {
    const owner = await (await browser.newContext()).newPage();
    const watch = watchErrors(owner);
    await login(owner, 'owner@example.com');
    await owner.goto(`/app/t/${slug}/portal/privacy`);

    const download = owner.waitForEvent('download');
    await owner.getByRole('link', { name: /Изтегли моите данни/ }).click();
    expect((await download).suggestedFilename()).toBe('my-data.json');

    await owner.getByRole('button', { name: 'Искам да изтриете данните ми' }).click();
    await owner.getByLabel(/Съобщение към домоуправителя/).fill('Преместих се.');
    await owner.getByRole('button', { name: 'Изпрати заявката' }).click();
    await expect(owner.getByText('Заявката чака отговор').first()).toBeVisible();
    watch.assertClean();

    await login(page, 'admin@example.com');
    await page.goto(`/app/t/${slug}/privacy-requests`);
    await expect(page.getByText('Преместих се.')).toBeVisible();
    await page.getByLabel('Отговор към заявителя').fill('Вие сте текущ собственик — записите се пазят по закон.');
    await page.getByRole('button', { name: 'Откажи' }).click();
    await expect(page.getByText('Отказана')).toBeVisible();
});

test('a general assembly runs from the invitation to the protocol: open, attendance, votes, close', async ({ page }) => {
    test.setTimeout(120_000);
    const watch = watchErrors(page);
    await login(page, 'admin@example.com');

    // The demo's extraordinary assembly of Блок 12 is already invited.
    await page.goto(`/app/t/${slug}/assemblies`);
    await page.getByRole('row', { name: /Свикано/ }).first().getByRole('link').first().click();
    await expect(page).toHaveURL(/\/assemblies\/[0-9a-f-]{36}$/);
    await expect(page.getByRole('heading', { level: 1 })).toContainText('Свикано');

    await page.getByRole('button', { name: 'Открий събранието' }).click();
    // the page changes by itself, without a reload
    await expect(page.getByRole('heading', { level: 1 })).toContainText('В ход');
    await expect(page.getByRole('button', { name: 'Запази присъствието' })).toBeVisible();

    // Everyone is present → quorum
    const present = page.locator('table tbody tr td:first-child input[type=checkbox]');
    const units = await present.count();
    expect(units).toBeGreaterThan(30);
    for (let i = 0; i < units; i++) await present.nth(i).check();
    await page.getByRole('button', { name: 'Запази присъствието' }).click();
    await expect(page.getByText(/Кворум: 100[,.]00 ?%/)).toBeVisible();

    // Everyone votes "for" on every item
    const forAll = page.getByRole('button', { name: /^За ✓ ×/ });
    await expect(forAll).toHaveCount(2); // the voters appear once the attendance is saved
    for (let i = 0; i < 2; i++) {
        await forAll.nth(i).click();
        await page.getByRole('button', { name: 'Запази гласовете' }).nth(i).click();
        await expect(page.getByText(/За 100[,.]00 ?%/).nth(i)).toBeVisible();
    }

    await page.getByRole('button', { name: 'Приключи събранието' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Приключи събранието' }).click(); // the confirmation
    await expect(page.getByRole('heading', { level: 1 })).toContainText('Приключило');
    await expect(page.getByRole('heading', { name: 'Резултат' })).toBeVisible();

    // The protocol is a real PDF
    const protocol = page.getByRole('link', { name: 'Протокол (PDF)' });
    await expect(protocol).toBeVisible();
    const response = await page.request.get(await protocol.getAttribute('href'));
    expect(response.status()).toBe(200);
    expect(response.headers()['content-type']).toContain('application/pdf');
    expect((await response.body()).subarray(0, 4).toString()).toBe('%PDF');

    watch.assertClean();
});

test('a bank statement in MT940 is imported, a payment is matched from its reference and confirmed', async ({ page }) => {
    test.setTimeout(90_000);
    const watch = watchErrors(page);
    await login(page, 'admin@example.com');

    // The first demo account is switched to the MT940 format …
    await page.goto(`/app/t/${slug}/bank-accounts`);
    await page.getByRole('link', { name: 'Редактирай' }).first().click();
    await page.getByLabel('Формат на извлечението').selectOption({ label: 'SWIFT MT940 (.sta, .mt940)' });
    await page.getByRole('button', { name: 'Запази' }).click();
    await expect(page).toHaveURL(/\/bank-accounts$/);

    // … and the sample statement uploaded.
    await page.goto(`/app/t/${slug}/bank/import`);
    await expect(page.getByText(/Сметката е настроена за формат SWIFT MT940/)).toBeVisible();
    await page.locator('input[type=file]').setInputFiles('database/samples/bank-statement-example.mt940');
    await page.getByRole('button', { name: 'Качи' }).click();
    await expect(page).toHaveURL(/\/bank-accounts\/[0-9a-f-]{36}\/transactions/);
    await expect(page.getByText('Ап. 12 вх. А такса 2026-03')).toBeVisible();

    // "Ап. 12 вх. А такса 2026-03" points at the unit: confirm the suggestion → a payment with a receipt
    const row = page.getByRole('row', { name: /Ап\. 12 вх\. А такса 2026-03/ });
    await expect(row.getByText('висока')).toBeVisible();
    await row.getByRole('button', { name: 'Потвърди' }).click();
    await expect(page.getByText(/2026-\d{6}/).first()).toBeVisible();                // the receipt number in the confirmation
    await expect(row).toHaveCount(0);                                                  // matched: it leaves the "unmatched" list by itself

    // importing the same statement again adds nothing
    await page.goto(`/app/t/${slug}/bank/import`);
    await page.locator('input[type=file]').setInputFiles('database/samples/bank-statement-example.mt940');
    await page.getByRole('button', { name: 'Качи' }).click();
    await expect(page.getByText(/нови движения 0/)).toBeVisible();

    watch.assertClean();
});

// Every link the menu offers a role must open: a visible link that answers 403/500 is a bug in the menu or in the page.
for (const [email, minLinks] of [['manager@example.com', 10], ['cashier@example.com', 6], ['board@example.com', 4], ['resident@example.com', 3], ['owner@example.com', 3]]) {
    test(`every menu link of ${email} opens (and the profile page too)`, async ({ browser }) => {
        test.setTimeout(120_000);
        const page = await (await browser.newContext()).newPage();
        const watch = watchErrors(page);
        await login(page, email);

        const links = await navigationLinks(page);
        expect(links.length, 'menu links').toBeGreaterThanOrEqual(minLinks);

        for (const path of [...links, '/app/profile']) {
            const response = await page.goto(path);
            expect(response?.status(), `${email} ${path}`).toBe(200);
            await page.waitForLoadState('networkidle');
        }

        watch.assertClean();
    });
}

// Last on purpose: it leaves a third building behind in the shared demo database.
test('a building is added and then edited from the switcher, in a modal, without leaving the page', async ({ page }) => {
    const watch = watchErrors(page);
    await login(page, 'admin@example.com');
    await page.goto(`/app/t/${slug}/charges`);

    await page.locator('button[aria-controls="building-panel"]').click();
    await page.getByRole('button', { name: 'Добави сграда' }).click();
    const dialog = page.getByRole('dialog', { name: 'Добави сграда' });
    await expect(dialog.getByLabel('Име')).toBeFocused();

    await dialog.getByRole('button', { name: 'Запази' }).click(); // empty: the server says what is missing, the modal stays
    await expect(dialog.getByText('Полето име е задължително.')).toBeVisible();

    await dialog.getByLabel('Име').fill('Нова сграда');
    await dialog.getByLabel('Адрес').fill('ул. Нова 1');
    await dialog.getByRole('button', { name: 'Запази' }).click();

    await expect(dialog).toBeHidden();
    await expect(page).toHaveURL(new RegExp(`/app/t/${slug}/charges$`)); // still on the list the member was on
    await expect(page.locator('button[aria-controls="building-panel"]')).toContainText('Нова сграда'); // and it is the active building now
    await expect(page.locator('tbody').getByText('Няма записи.')).toBeVisible(); // a new building has no charges yet

    await page.locator('button[aria-controls="building-panel"]').click();
    await page.getByRole('button', { name: 'Редактирай сградата: Нова сграда' }).click();
    const edit = page.getByRole('dialog', { name: 'Редакция на сграда' });
    await expect(edit.getByLabel('Име')).toHaveValue('Нова сграда');
    await edit.getByLabel('Име').fill('Преименувана сграда');
    await expect(edit.getByText('Има незапазени промени')).toBeVisible();
    await edit.getByRole('button', { name: 'Запази' }).click();

    // saved: the modal closes
    await expect(edit).toBeHidden();
    await expect(page.locator('button[aria-controls="building-panel"]')).toContainText('Преименувана сграда');
    await page.locator('button[aria-controls="building-panel"]').click();
    await page.getByRole('button', { name: 'Редактирай сградата: Преименувана сграда' }).click();
    await expect(edit.getByLabel('Име')).toHaveValue('Преименувана сграда');
    await edit.getByRole('button', { name: 'Затвори', exact: true }).last().click(); // nothing changed: it closes without asking
    await expect(edit).toBeHidden();

    watch.assertClean();
});

/** Opens the active building's modal from the switcher. */
async function openBuilding(page) {
    await page.locator('button[aria-controls="building-panel"]').click();
    await page.getByRole('button', { name: /^Редактирай сградата/ }).first().click();
    return page.getByRole('dialog', { name: 'Редакция на сграда' });
}

test('unit types are kept in the building modal, in their own tab, and the menu no longer lists buildings or unit types', async ({ page }) => {
    const watch = watchErrors(page);
    await login(page, 'admin@example.com');
    await page.goto(`/app/t/${slug}/charges`);

    await expect(page.locator('nav#main-nav a', { hasText: /^Сгради$/ })).toHaveCount(0);
    await expect(page.locator('nav#main-nav a', { hasText: /Видове/ })).toHaveCount(0);

    let dialog = await openBuilding(page);
    await expect(dialog.getByRole('tab', { name: 'Основни' })).toHaveAttribute('aria-selected', 'true');
    await expect(dialog.getByRole('tab')).toHaveText(['Основни', 'Входове', 'Длъжностни лица', 'Видове имоти', 'Регистър']);

    const panel = dialog.locator('#b-panel-types');
    const rows = panel.locator('li:has(button)'); // real rows only: the loading skeleton is made of `li` too
    const typesTab = async () => {
        await dialog.getByRole('tab', { name: 'Видове имоти' }).click();
        await expect(rows.first()).toBeVisible();
    };
    await typesTab();
    const before = await rows.count();

    await panel.getByRole('button', { name: '+ Добави вид' }).click();
    await expect(panel.getByLabel('Наименование').last()).toBeFocused();
    await panel.getByLabel('Наименование').last().fill('Складове за тест');
    await dialog.getByRole('button', { name: 'Запази' }).click();
    await expect(dialog).toBeHidden(); // saved: the modal closes

    dialog = await openBuilding(page);
    await typesTab();
    await expect(rows).toHaveCount(before + 1);
    await expect(panel.getByLabel('Наименование')).toHaveCount(0); // saved kinds are read as lines
    await panel.getByRole('button', { name: 'Редактирай: Складове за тест' }).click();
    await expect(panel.getByLabel('Наименование')).toHaveValue('Складове за тест');
    await panel.getByRole('button', { name: 'Готово' }).click();
    await expect(panel.getByLabel('Наименование')).toHaveCount(0);
    await panel.getByRole('button', { name: 'Премахни: Складове за тест' }).click();
    await expect(rows).toHaveCount(before);

    // closing with a change not saved asks first; Escape closes only that question
    await dialog.getByRole('button', { name: 'Затвори', exact: true }).last().click(); // the footer's; the × at the top has the same name
    const question = page.getByRole('dialog', { name: 'Промените още не са запазени. Да се затвори ли без тях?' });
    await expect(question).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(question).toBeHidden();
    await expect(dialog).toBeVisible();

    // the page behind does not scroll while the modal is open, also once the question over it has closed; a click beside it does not close it
    await page.mouse.move(100, 400);
    await page.mouse.wheel(0, 800);
    await page.waitForTimeout(200);
    expect(await page.evaluate(() => window.scrollY)).toBe(0);
    await page.mouse.click(100, 400);
    await expect(dialog).toBeVisible();

    await dialog.getByRole('button', { name: 'Запази' }).click();
    await expect(dialog).toBeHidden();
    await page.mouse.wheel(0, 800); // and it scrolls again once the modal is closed
    await expect.poll(() => page.evaluate(() => window.scrollY)).toBeGreaterThan(0);

    watch.assertClean();
});

test('the dashboard warns that the board is not registered and its link opens the building on the registry tab', async ({ page }) => {
    const watch = watchErrors(page);
    await login(page, 'admin@example.com');
    await page.goto(`/app/t/${slug}`);

    const banner = page.getByRole('status').filter({ hasText: 'не е вписан в регистъра' });
    await banner.getByRole('button', { name: 'Към данните за вписване' }).click();
    const dialog = page.getByRole('dialog', { name: 'Редакция на сграда' });
    await expect(dialog.getByRole('tab', { name: 'Регистър' })).toHaveAttribute('aria-selected', 'true');
    await expect(dialog.locator('#b-panel-registry')).toBeVisible();

    // the way to the register: its steps, and the long explanations folded behind a «?»
    const registry = dialog.locator('#b-panel-registry');
    for (const step of ['Данни за вписване', '1. Събрание за избор', '2. Подаване в общината', '3. Отговор от общината', 'БУЛСТАТ (отделна регистрация)']) {
        await expect(registry.getByRole('heading', { name: step })).toBeVisible();
    }
    await expect(registry.getByText('(ЕКАТТЕ.квартал.имот.сграда)')).toHaveCount(0);
    await registry.getByRole('button', { name: 'Обяснение: Идентификатор на сградата' }).click();
    await expect(registry.getByText('(ЕКАТТЕ.квартал.имот.сграда)')).toBeVisible();

    watch.assertClean();
});

test('entrances and officers are kept in the building modal, and the building figures are on the dashboard', async ({ page }) => {
    const watch = watchErrors(page);
    await login(page, 'admin@example.com');
    await page.goto(`/app/t/${slug}`);

    await expect(page.getByText('Общо идеални части на обектите')).toBeVisible(); // the active building's figures, no page of its own any more
    expect((await page.request.get(`/app/t/${slug}/buildings`)).ok()).toBe(false);

    const dialog = await openBuilding(page);
    const save = dialog.getByRole('button', { name: 'Запази' });

    await dialog.getByRole('tab', { name: 'Входове' }).click();
    const entrances = dialog.locator('#b-panel-entrances');
    await entrances.getByRole('button', { name: '+ Добави вход' }).click();
    await entrances.getByLabel('Вход', { exact: true }).last().fill('А'); // the name of an entrance there already

    // the error sends the member back to its tab, from wherever they saved
    await dialog.getByRole('tab', { name: 'Основни' }).click();
    await save.click();
    await expect(dialog.getByRole('tab', { name: /^Входове/ })).toHaveAttribute('aria-selected', 'true');
    await expect(entrances.getByText('Вече има вход с това име.')).toBeVisible();
    await entrances.getByLabel('Вход', { exact: true }).last().fill('Т9');

    await dialog.getByRole('tab', { name: 'Длъжностни лица' }).click();
    const officers = dialog.locator('#b-panel-officers');
    await officers.getByRole('button', { name: '+ Добави' }).click();
    await officers.getByLabel('Ново лице').fill('Тестов Председател');

    await save.click(); // both tabs at once
    await expect(dialog).toBeHidden();

    await openBuilding(page);
    await dialog.getByRole('tab', { name: 'Длъжностни лица' }).click();
    await expect(officers.locator('li', { hasText: 'Тестов Председател' })).toBeVisible(); // a saved row names its person
    await expect(officers.locator('li', { hasText: 'Тестов Председател' })).toContainText('без срок'); // and reads as a line: post and term, no fields
    await expect(officers.getByLabel('Длъжност')).toHaveCount(0);
    await officers.getByRole('button', { name: 'Редактирай: Тестов Председател' }).click();
    await expect(officers.getByLabel('Длъжност')).toHaveCount(1);
    await officers.getByRole('button', { name: 'Готово' }).click();
    await expect(officers.getByLabel('Длъжност')).toHaveCount(0);
    await officers.getByRole('button', { name: 'Премахни: Тестов Председател' }).click();
    await dialog.getByRole('tab', { name: 'Входове' }).click();
    await expect(entrances.locator('li', { hasText: 'Вход А' }).first()).toContainText('Етажи: 6'); // saved entrances are read as lines, not as fields
    await expect(entrances.getByLabel('Вход', { exact: true })).toHaveCount(0);
    await entrances.getByRole('button', { name: 'Редактирай: Вход А' }).click();
    await expect(entrances.getByLabel('Вход', { exact: true })).toHaveValue('А');
    await entrances.getByRole('button', { name: 'Готово' }).click();
    await expect(entrances.getByLabel('Вход', { exact: true })).toHaveCount(0);
    await entrances.getByRole('button', { name: 'Премахни: Вход Т9' }).click();
    await save.click();
    await expect(dialog).toBeHidden();

    await openBuilding(page);
    await dialog.getByRole('tab', { name: 'Длъжностни лица' }).click();
    await expect(officers.locator('li', { hasText: 'Председател на УС' }).first()).toBeVisible();
    await expect(officers.locator('li', { hasText: 'Тестов Председател' })).toHaveCount(0);

    watch.assertClean();
});

test('the expense form keeps its categories and suppliers in panels saved at once, and picks the one just added', async ({ page }) => {
    const watch = watchErrors(page);
    await login(page, 'admin@example.com');
    await page.goto(`/app/t/${slug}/expenses/create`);
    await page.getByLabel('Описание').fill('остава на мястото си');

    await page.getByRole('button', { name: 'Управление' }).first().click();
    const categories = page.getByRole('dialog', { name: 'Категории разходи' });
    await categories.getByRole('button', { name: '+ Добави категория' }).click();
    await categories.getByLabel('Име').last().fill('Озеленяване');
    await categories.getByRole('button', { name: 'Запази' }).click();
    await expect(categories).toBeHidden(); // saved: the panel closes
    await expect(page.locator('#category_id option:checked')).toHaveText('Озеленяване');

    await page.getByRole('button', { name: 'Управление' }).nth(1).click();
    const suppliers = page.getByRole('dialog', { name: 'Доставчици' });
    await suppliers.getByRole('button', { name: '+ Нов доставчик' }).click();
    await suppliers.getByRole('button', { name: 'Запази' }).click(); // a supplier needs a name: its row stays open with the message
    await expect(suppliers.getByText('Полето име е задължително.')).toBeVisible();
    await suppliers.getByLabel('Наименование').last().fill('Зелен двор ООД');
    await suppliers.getByRole('button', { name: 'Запази' }).click();
    await expect(suppliers).toBeHidden();
    await expect(page.locator('#supplier_id option:checked')).toHaveText('Зелен двор ООД');
    await expect(page.getByLabel('Описание')).toHaveValue('остава на мястото си'); // the form behind kept what was typed

    watch.assertClean();
});

test('the building modal is a panel on the right half of a desktop and the whole screen of a phone, its save button always in view', async ({ page }) => {
    const watch = watchErrors(page);
    await login(page, 'admin@example.com');
    await page.goto(`/app/t/${slug}`);

    const box = async () => (await (await openBuilding(page)).getByRole('button', { name: 'Запази' }).locator('xpath=ancestor::form').boundingBox());
    let b = await box();
    const viewport = page.viewportSize();
    expect(Math.round(b.x + b.width)).toBe(viewport.width);
    expect(b.width).toBeLessThan(viewport.width * 0.6);
    expect(Math.round(b.height)).toBe(viewport.height);

    const dialog = page.getByRole('dialog', { name: 'Редакция на сграда' });
    await dialog.getByRole('tab', { name: 'Регистър' }).click();
    await expect(dialog.getByRole('button', { name: 'Запази' })).toBeInViewport();
    await dialog.getByRole('button', { name: 'Затвори', exact: true }).last().click(); // the footer's; the × at the top has the same name
    await expect(dialog).toBeHidden();

    await page.setViewportSize({ width: 390, height: 844 });
    await page.getByRole('navigation', { name: 'Бърза навигация' }).getByRole('button', { name: 'Меню' }).click(); // the switcher is in the menu on a phone
    b = await box();
    expect([Math.round(b.x), Math.round(b.width), Math.round(b.height)]).toEqual([0, 390, 844]);
    await expect(dialog.getByRole('button', { name: 'Запази' })).toBeInViewport();

    watch.assertClean();
});

test('on a phone the daily places sit in a bar at the foot, with the full menu behind its last button; a desktop has no such bar', async ({ page }) => {
    const watch = watchErrors(page);
    await login(page, 'admin@example.com');
    const bar = page.getByRole('navigation', { name: 'Бърза навигация' });

    await page.setViewportSize({ width: 390, height: 780 });
    await page.goto(`/app/t/${slug}`);
    await expect(bar).toBeVisible();
    await expect(bar.getByRole('link', { name: 'Табло' })).toHaveAttribute('aria-current', 'page');
    await bar.getByRole('link', { name: 'Плащания' }).click();
    await expect(page).toHaveURL(/\/payments$/);
    await expect(bar.getByRole('link', { name: 'Плащания' })).toHaveAttribute('aria-current', 'page');
    const box = await bar.boundingBox();
    expect(box.y + box.height).toBeCloseTo(780, 0); // it sits on the bottom edge
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await bar.getByRole('button', { name: 'Меню' }).click();
    await expect(page.locator('#main-nav')).toBeVisible();
    await page.keyboard.press('Escape');

    await page.setViewportSize({ width: 1280, height: 800 });
    await expect(bar).toBeHidden();
    watch.assertClean();
});

test('on a phone a list keeps its filters behind one button that counts what is set; a desktop shows them all', async ({ page }) => {
    const watch = watchErrors(page);
    await login(page, 'admin@example.com');
    await page.setViewportSize({ width: 390, height: 780 });
    await page.goto(`/app/t/${slug}/signals`);

    const category = page.getByLabel('Категория', { exact: true });
    await expect(category).toBeHidden();
    await page.getByRole('button', { name: /Филтри/ }).click();
    await expect(category).toBeVisible();
    await category.selectOption({ index: 1 });
    await expect(page.getByRole('button', { name: /Филтри/ })).toContainText('1'); // it counts what is set

    await page.setViewportSize({ width: 1280, height: 800 });
    await expect(page.getByRole('button', { name: /Филтри/ })).toBeHidden();
    await expect(category).toBeVisible();
    watch.assertClean();
});

test('on a phone the save button of a form stays in view, above the tab bar, while the form scrolls', async ({ page }) => {
    const watch = watchErrors(page);
    await login(page, 'admin@example.com');
    await page.setViewportSize({ width: 390, height: 780 });
    await page.goto(`/app/t/${slug}/units/create`);

    const save = page.getByRole('button', { name: 'Запази', exact: true });
    const bar = page.getByRole('navigation', { name: 'Бърза навигация' });
    await expect(save).toBeInViewport({ ratio: 1 }); // visible without scrolling, though the form is longer than the screen
    const [s, t] = [await save.boundingBox(), await bar.boundingBox()];
    expect(s.y + s.height).toBeLessThanOrEqual(t.y); // and not under the tab bar
    expect(await page.evaluate(() => document.documentElement.scrollHeight > innerHeight + 100)).toBe(true);
    watch.assertClean();
});

test('the ideal parts of a unit are explained in a popover from an info icon by the field title, and Esc closes it', async ({ page }) => {
    const watch = watchErrors(page);
    await login(page, 'admin@example.com');
    await page.goto(`/app/t/${slug}/units/create`);

    const info = page.getByRole('button', { name: 'Обяснение: Идеални части' });
    await expect(page.getByText('Откъде да ги вземете:')).toBeHidden();
    await info.click();
    await expect(page.getByText('Откъде да ги вземете:')).toBeVisible();
    await expect(page.getByText('нотариалния акт на имота', { exact: false })).toBeVisible();
    await page.screenshot({ path: process.env.SHOT || 'test-results/ideal-parts.png' });
    await page.keyboard.press('Escape');
    await expect(page.getByText('Откъде да ги вземете:')).toBeHidden();
    watch.assertClean();
});

test('an owner of several units sees what is owed across all of them first, and the payment details folded', async ({ browser }) => {
    const context = await browser.newContext({ viewport: { width: 390, height: 844 }, locale: 'bg-BG' });
    const page = await context.newPage();
    const watch = watchErrors(page);
    await login(page, 'owner@example.com');
    await expect(page.getByText('Общо дължимо')).toBeVisible();
    await expect(page.locator('nav[aria-label="Акаунт и известия"]')).toContainText('Блок 12'); // the building the owner lives in is named at the top
    await expect(page.locator('#main-nav a svg').first()).toBeAttached(); // and every menu link has its icon
    expect(await page.locator('#main-nav ul a').count()).toBe(await page.locator('#main-nav ul a svg').count());
    await expect(page.locator('details').first()).not.toHaveAttribute('open', ''); // two units: the payment details wait to be opened
    await page.getByText('Как да платите').first().click();
    await expect(page.getByText(/BG47 DSKB/).first()).toBeVisible();
    watch.assertClean();
    await context.close();
});

test('a page form brings its first error into view, and asks before what was typed is left behind', async ({ page }) => {
    const watch = watchErrors(page);
    await login(page, 'admin@example.com');
    await page.setViewportSize({ width: 390, height: 780 });
    await page.goto(`/app/t/${slug}/units/create`);

    await page.locator('#area').fill('55');
    await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
    await page.getByRole('button', { name: 'Запази', exact: true }).click(); // the number is missing: the server says so, under the field
    const error = page.locator('[data-field-error]').filter({ hasText: /номер/i }).first();
    await expect(error).toBeInViewport();
    await expect(page.locator('#number')).toBeFocused();

    await page.getByRole('link', { name: 'Отказ' }).click();
    const dialog = page.getByRole('dialog').filter({ hasText: 'Да напуснете ли страницата' });
    await expect(dialog).toBeVisible();
    await page.keyboard.press('Escape'); // stays, with what was typed
    await expect(dialog).toBeHidden();
    await expect(page).toHaveURL(/units\/create/);
    await expect(page.locator('#area')).toHaveValue('55');

    await page.getByRole('link', { name: 'Отказ' }).click();
    await page.getByRole('button', { name: 'Напусни без запазване' }).click();
    await expect(page).toHaveURL(new RegExp(`/app/t/${slug}/units$`));
    watch.assertClean();
});

test('forms have no building field: what is added goes to the building in use, and only documents and announcements may go to the whole organization', async ({ page }) => {
    const watch = watchErrors(page);
    await login(page, 'admin@example.com');
    for (const path of ['expenses/create', 'units/create', 'assemblies/create', 'signals/create', 'contracts/create', 'fee-schedules/create', 'documents/create', 'announcements/create']) {
        await page.goto(`/app/t/${slug}/${path}`);
        await expect(page.locator('main form').first()).toBeVisible();
        await expect(page.locator('main form').getByLabel('Сграда', { exact: true }), path).toHaveCount(0);
    }
    await page.goto(`/app/t/${slug}/documents/create`);
    await expect(page.getByLabel('За цялата организация, не само за тази сграда')).not.toBeChecked();
    await page.goto(`/app/t/${slug}/announcements/create`);
    const wide = page.getByLabel('До всички сгради на организацията');
    await expect(page.getByLabel('Вход', { exact: true })).toBeEnabled();
    await wide.check();
    await expect(page.getByLabel('Вход', { exact: true })).toBeDisabled(); // every building: no entrance to pick
    watch.assertClean();
});

test('dates are written and picked the Bulgarian way, and a file field speaks Bulgarian, whatever the browser language', async ({ page }) => {
    const watch = watchErrors(page);
    await login(page, 'admin@example.com');
    await page.goto(`/app/t/${slug}/expenses/create`);

    const incurred = page.locator('#incurred_on');
    await expect(incurred).toHaveValue(/^\d{2}\.\d{2}\.\d{4}$/); // today, as дд.мм.гггг
    await incurred.fill('3.11.26');
    await incurred.blur();
    await expect(incurred).toHaveValue('03.11.2026');

    const paid = page.locator('#paid_on');
    await expect(paid).toHaveAttribute('placeholder', 'дд.мм.гггг');
    await paid.locator('xpath=following-sibling::button').click();
    const calendar = page.getByRole('dialog', { name: 'Избор на дата' });
    await expect(calendar).toBeVisible();
    await expect(calendar.getByRole('button', { name: 'Предишен месец' })).toBeVisible();
    await calendar.getByRole('button', { name: 'Предишен месец' }).click();
    const first = new Date(new Date().getFullYear(), new Date().getMonth() - 1, 1); // the 1st of last month
    await calendar.getByRole('button', { name: new RegExp(`, ${new Intl.DateTimeFormat('bg-BG', { day: 'numeric', month: 'long', year: 'numeric' }).format(first)}$`) }).click();
    await expect(calendar).toBeHidden();
    await expect(paid).toHaveValue(`01.${String(first.getMonth() + 1).padStart(2, '0')}.${first.getFullYear()}`);

    await paid.locator('xpath=following-sibling::button').click();
    await page.keyboard.press('Escape'); // closes the calendar, not the page
    await expect(page.getByRole('dialog', { name: 'Избор на дата' })).toBeHidden();
    await expect(paid).toBeFocused();

    await expect(page.getByText('Избери файл', { exact: true })).toBeVisible();
    await expect(page.getByText('Няма избран файл')).toBeVisible();
    await page.locator('#attachment').setInputFiles({ name: 'faktura.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4') });
    await expect(page.getByText('faktura.pdf')).toBeVisible();
    watch.assertClean();
});

test('a name in a list opens the record, and its rare actions sit at the top right, as on every record page', async ({ page }) => {
    const watch = watchErrors(page);
    await login(page, 'admin@example.com');
    await page.goto(`/app/t/${slug}/persons`);
    await expect(page.locator('tbody').getByRole('button', { name: 'Изтрий' })).toHaveCount(0); // no delete on every row
    await page.locator('tbody a').first().click();
    await expect(page).toHaveURL(/\/persons\/[0-9a-f-]{36}\/edit$/);
    const more = page.getByRole('banner');
    await expect(more.getByRole('button', { name: 'Анонимизирай' })).toBeVisible();
    await expect(more.getByRole('button', { name: 'Изтрий' })).toBeVisible();
    watch.assertClean();
});
