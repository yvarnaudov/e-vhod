import { expect } from '@playwright/test';

/** Collects JavaScript errors and failed console messages of a page; call `.assertClean()` at the end of a test. */
export function watchErrors(page) {
    const errors = [];
    page.on('pageerror', (e) => errors.push(`pageerror: ${e.message}`));
    page.on('console', (m) => m.type() === 'error' && errors.push(`console: ${m.text()}`));

    return { errors, assertClean: () => expect(errors, 'browser errors').toEqual([]) };
}

export async function login(page, email, password = 'evhod-demo-2026') {
    await page.goto('/app/login');
    await page.locator('input[type=email]').fill(email);
    await page.locator('input[type=password]').fill(password);
    await page.keyboard.press('Enter');
    await page.waitForURL(/\/(t\/|tenants)/);

    // Members of several organizations land on the switcher: pick the demo one.
    if (new URL(page.url()).pathname === '/app/tenants') await page.goto('/app/t/vitosha');
}

/** Every link of the top navigation (the dropdown menus are in the DOM even when closed). */
export async function navigationLinks(page) {
    const hrefs = await page.locator('nav a[href*="/t/"]').evaluateAll((as) => as.map((a) => a.pathname));

    return [...new Set(hrefs)].filter((h) => !/\/logout|\/impersonat/.test(h));
}
