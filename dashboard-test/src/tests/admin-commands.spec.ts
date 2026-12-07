import { test, expect, type Browser, type Page } from '@playwright/test';
import { collect } from '../lib/collect.js';
import { authFile } from '../lib/api.js';
import { BASE, DESTRUCTIVE, HAS_ADMIN, shotDir } from '../lib/env.js';

/**
 * 管理后台 · 运行命令：/admin/commands
 *
 * 后端是 v3：admin/commands（白名单）、admin/command-runs（启动记录、启动、单条带输出）。
 * 管理员账号由 E2E_ADMIN_USER / E2E_ADMIN_PASS 配置（没配就跳过管理员用例）。
 *
 * 真正启动命令的用例跑的是 `credits:settle-activity --date=<前天>`：可重复执行（同一用户同一天的积分覆盖）。
 * **它要求服务器上有 worker 在跑**（`php artisan mq:admin.command`），否则任务一直排队、用例超时失败，
 * 而且之后这条命令再启动都是 409，要等 worker 起来把它跑完。启动记录不删，留着看。
 *
 * 批量用例跑 `upgrade:chapter.dynamic.weekly --book=93,94` 再 `--book=94,95`（每周任务本来就会跑，单本书约 40 秒）：
 * 前端逐个调用单条接口，每本书一个任务；第二次里 94 还在排队或运行，被跳过。
 *
 * 截图输出目录由 E2E_SHOT 指定，默认 testlog/assets/admin-commands_latest。
 */
const SHOT = shotDir('admin-commands');
const shot = (page: Page, name: string) => page.screenshot({ path: `${SHOT}/${name}.png`, fullPage: true });

async function openAdmin(browser: Browser) {
  const ctx = await browser.newContext({ baseURL: BASE, storageState: authFile('admin') });
  const page = await ctx.newPage();
  const log = collect(page);
  await page.goto('admin/commands');
  await expect(page.getByRole('heading', { name: '运行命令' })).toBeVisible();
  return { ctx, page, log };
}

/** 启动弹窗里选命令（Select 可搜索） */
async function pickCommand(page: Page, name: string) {
  const dialog = page.getByRole('dialog');
  await dialog.getByLabel('命令').fill(name);
  await page.locator('.ant-select-dropdown:visible .ant-select-item-option', { hasText: name }).first().click();
  return dialog;
}

const toast = (page: Page, text: string | RegExp) => page.locator('.ant-message').getByText(text);

test('普通用户打开 /admin/commands 看到 403', async ({ page }) => {
  const log = collect(page);
  await page.goto('admin/commands');
  await expect(page.getByText('只有管理员可以访问这个页面。')).toBeVisible();
  log.dump('普通用户 403');
});

test.describe('管理员', () => {
  test.skip(!HAS_ADMIN, '未配置 E2E_ADMIN_USER / E2E_ADMIN_PASS');

  test('页面：菜单、启动记录表、启动弹窗按白名单渲染参数', async ({ browser }) => {
    const { ctx, page, log } = await openAdmin(browser);

    await expect(page.locator('.ant-menu-item-selected')).toContainText('运行命令');
    await expect(page.getByText('有排队或运行中的命令时每 5 分钟自动刷新')).toBeVisible();
    await expect(page.locator('.ant-table')).toBeVisible();
    await shot(page, '01-page');

    await page.getByRole('button', { name: '启动命令' }).click();
    const dialog = await pickCommand(page, 'opensearch:index-tipitaka');
    // 命令说明、位置参数 book（必填）、选项 --granularity（下拉，默认 all）、--resume（开关）
    await expect(dialog.getByText('Index Pali data into OpenSearch')).toBeVisible();
    await expect(dialog.getByText('book', { exact: true })).toBeVisible();
    await expect(dialog.getByText('--granularity')).toBeVisible();
    await expect(dialog.getByText('默认 all')).toBeVisible();
    await expect(dialog.getByRole('switch').first()).toBeVisible();
    // 不填必填参数直接启动：前端拦下，不发请求
    await dialog.getByRole('button', { name: '启 动' }).click();
    await expect(dialog.locator('.ant-form-item-explain-error').first()).toBeVisible();
    await shot(page, '02-start-modal');
    await dialog.getByRole('button', { name: /取 ?消|Cancel/ }).click();

    expect(log.all, '控制台与 HTTP 错误').toEqual([]);
    log.dump('页面');
    await ctx.close();
  });

  test('启动 credits:settle-activity：排队 → worker 执行 → 成功，抽屉里看到输出', async ({ browser }) => {
    test.skip(!DESTRUCTIVE, 'E2E_DESTRUCTIVE=0');
    const { ctx, page, log } = await openAdmin(browser);
    const day = new Date(Date.now() - 2 * 86400_000).toISOString().slice(0, 10);

    await page.getByRole('button', { name: '启动命令' }).click();
    const dialog = await pickCommand(page, 'credits:settle-activity');
    // DatePicker 的输入框没有关联到表单标签，按控件找；像用户一样在日历上点那一天
    const date = dialog.locator('.ant-picker input');
    await date.click();
    await page.locator(`.ant-picker-dropdown:visible td[title="${day}"]`).click();
    await expect(date).toHaveValue(day);
    await dialog.getByRole('button', { name: '启 动' }).click();
    await expect(toast(page, 'credits:settle-activity 已排队')).toBeVisible();

    // 启动后自动打开详情抽屉
    const drawer = page.getByRole('dialog', { name: '命令详情' });
    await expect(drawer.getByText(`credits:settle-activity --date=${day}`)).toBeVisible();

    // 不等 5 分钟的轮询：手动刷新直到成功（worker 一般几秒内跑完）
    await expect(async () => {
      await drawer.getByRole('button', { name: '刷新' }).click();
      await expect(drawer.getByText('成功')).toBeVisible({ timeout: 2000 });
    }).toPass({ timeout: 60_000 });
    await expect(drawer.getByText('退出码 0')).toBeVisible();
    await expect(drawer.locator('pre')).toContainText(`${day}：结算了`);
    await shot(page, '03-drawer-succeeded');
    await page.keyboard.press('Escape');
    await expect(drawer).toBeHidden();

    // 表格里最新一行就是它
    await page.getByRole('button', { name: '刷新' }).click();
    const first = page.locator('.ant-table-tbody tr.ant-table-row').first();
    await expect(first).toContainText(`credits:settle-activity --date=${day}`);
    await expect(first).toContainText('成功');
    await shot(page, '04-table');

    expect(log.all, '控制台与 HTTP 错误').toEqual([]);
    log.dump('启动命令');
    await ctx.close();
  });

  test('整数参数多值写法：预览任务数、写法校验、超过上限不能提交', async ({ browser }) => {
    const { ctx, page, log } = await openAdmin(browser);
    await page.getByRole('button', { name: '启动命令' }).click();
    const dialog = await pickCommand(page, 'opensearch:index-tipitaka');
    const book = dialog.locator('#arguments_book');
    const para = dialog.locator('#options_para');

    await book.fill('1-217');
    await expect(dialog.getByText('将按参数组合逐个创建 217 个任务')).toBeVisible();
    await expect(dialog.getByRole('button', { name: '启动 217 个' })).toBeEnabled();
    await shot(page, '05-batch-preview');

    await book.fill('9-3');
    await expect(dialog.getByText(/写法如 1-217/)).toBeVisible();

    // 两个参数都写多值：笛卡尔积 3 × 200 = 600，超过 500
    await book.fill('3,4,5');
    await para.fill('1-200');
    await expect(dialog.getByText('展开后有 600 个任务，一次最多 500 个')).toBeVisible();
    await expect(dialog.getByRole('button', { name: '启动 600 个' })).toBeDisabled();
    await shot(page, '06-batch-too-many');
    await dialog.getByRole('button', { name: /取 ?消|Cancel/ }).click();

    expect(log.all, '控制台与 HTTP 错误').toEqual([]);
    log.dump('多值写法');
    await ctx.close();
  });

  test('批量启动：每本书一个任务，依次执行；参数相同的还在跑就跳过', async ({ browser }) => {
    test.skip(!DESTRUCTIVE, 'E2E_DESTRUCTIVE=0');
    test.setTimeout(240_000);
    const { ctx, page, log } = await openAdmin(browser);
    const rows = page.locator('.ant-table-tbody tr.ant-table-row');

    const start = async (books: string) => {
      await page.getByRole('button', { name: '启动命令' }).click();
      const dialog = await pickCommand(page, 'upgrade:chapter.dynamic.weekly');
      await dialog.locator('#options_book').fill(books);
      await dialog.getByRole('button', { name: '启动 2 个' }).click();
      await expect(dialog).toBeHidden();
    };

    await start('93,94');
    await expect(toast(page, '已排队 2 个')).toBeVisible();
    await expect(rows.nth(0)).toContainText('upgrade:chapter.dynamic.weekly --book=94');
    await expect(rows.nth(1)).toContainText('upgrade:chapter.dynamic.weekly --book=93');

    // 94 还在排队或运行（93 要跑约 40 秒），再启动 94,95：94 跳过，95 排上
    await start('94,95');
    await expect(toast(page, '已排队 1 个；1 个相同参数的任务已在排队或运行，已跳过')).toBeVisible();
    await expect(rows.nth(0)).toContainText('--book=95');
    await shot(page, '07-batch-queued');

    // worker 依次跑完三个
    await expect(async () => {
      await page.getByRole('button', { name: '刷新' }).click();
      for (const i of [0, 1, 2]) {
        await expect(rows.nth(i)).toContainText('成功', { timeout: 2000 });
      }
    }).toPass({ timeout: 200_000, intervals: [5_000] });
    await shot(page, '08-batch-done');

    // 94 那次 409 是预期的（跳过），其余不应有错误
    expect(log.all.filter((l) => !l.includes('[HTTP 409]') && !l.includes('status of 409')), '控制台与 HTTP 错误').toEqual([]);
    log.dump('批量启动');
    await ctx.close();
  });
});
