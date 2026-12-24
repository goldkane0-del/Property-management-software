import { defineConfig } from '@playwright/test';

export default defineConfig({
  testDir: 'tests/e2e',
  forbidOnly: !!process.env.CI,
  reporter: 'list',
  use: { baseURL: process.env.WEB_URL ?? 'http://localhost:5173', trace: 'retain-on-failure' },
  projects: [360, 768, 1280].map((width) => ({
    name: `${width}px`,
    use: { viewport: { width, height: 800 } },
  })),
});
