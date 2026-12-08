import { defineConfig, devices } from '@playwright/test';

// Browser smoke tests against a freshly seeded demo database. They share state (one run = one database), so they run serially.
//   - With E2E_BASE_URL set (e.g. the Docker helper `e2e/docker-server.sh`) they only drive that server.
//   - Otherwise Playwright starts its own: PHP + a SQLite file, `migrate:fresh --seed`, `php -S` (not `artisan serve`,
//     which drops environment variables that also exist in .env).
// Needs a built frontend (`npm run build`) and `npx playwright install chromium`.
const port = process.env.E2E_PORT ?? '8099';
const external = process.env.E2E_BASE_URL;

export default defineConfig({
    testDir: './e2e',
    workers: 1,
    fullyParallel: false,
    retries: process.env.CI ? 1 : 0,
    reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
    use: {
        baseURL: external ?? `http://127.0.0.1:${port}`,
        locale: 'bg-BG',
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
    projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
    webServer: external
        ? undefined
        : {
              command: `sh -c "touch database/e2e.sqlite && php artisan migrate:fresh --seed --force && cd public && php -S 127.0.0.1:${port} ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php"`,
              url: `http://127.0.0.1:${port}/app/login`,
              reuseExistingServer: false,
              timeout: 180_000,
              env: {
                  APP_ENV: 'local', APP_DEBUG: 'true', APP_URL: `http://127.0.0.1:${port}`,
                  DB_CONNECTION: 'sqlite', DB_DATABASE: 'database/e2e.sqlite', DB_URL: '',
                  SESSION_DRIVER: 'file', CACHE_STORE: 'file', QUEUE_CONNECTION: 'sync', MAIL_MAILER: 'log', SCOUT_DRIVER: 'database',
                  PHP_CLI_SERVER_WORKERS: '4',
              },
          },
});
