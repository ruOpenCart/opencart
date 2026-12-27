// Run only from accept21-re.ps1 -CheckLogs on a disposable installation.
const { chromium } = require('playwright')
const fs = require('node:fs')
const assert = require('node:assert/strict')

async function inspect() {
  const port = Number(process.argv[2])
  assert([4420, 4422].includes(port))
  const root = 'http://127.0.0.1:' + port + '/admin/'
  const browser = await chromium.launch({ channel: 'chrome' })
  try {
    const page = await browser.newPage()
    await page.goto(root)
    await page.fill('#input-username', 'admin')
    await page.fill('#input-password', 'admin')
    await page.click('button[type=submit]')
    await page.waitForURL(/user_token=/)
    const token = new URL(page.url()).searchParams.get('user_token')
    assert(token)
    for (const lang of ['ru-ru', 'en-gb']) {
      await page.context().addCookies([{ name: 'language', value: lang, url: root }])
      for (const mode of ['light', 'dark']) {
        const narrow = port === 4422 && mode === 'dark'
        await page.setViewportSize(narrow ? { width: 390, height: 844 } : { width: 1728, height: 1266 })
        await page.evaluate(value => localStorage.setItem('ocn.admin.appearance:/admin/', value), mode)
        await page.goto(root + 'index.php?route=extension/ocn_updater/other/updater&user_token=' + token)
        assert.equal(await page.locator('html').getAttribute('data-bs-theme'), mode)
        for (const slug of ['updater', 'kit']) {
          const docs = 'https://opencart.name/projects/ocn/' + slug
          const git = 'https://github.com/ruOpenCart/ocn-' + slug
          for (const href of [docs, git]) {
            const button = page.locator('a[href="' + href + '"][aria-label]').first()
            assert.equal(await button.getAttribute('target'), '_blank')
            assert.equal(await button.getAttribute('rel'), 'noopener noreferrer')
            assert((await button.getAttribute('aria-label')).includes(slug === 'kit' ? 'OCN Kit' : 'OCN Updater'))
          }
        }
        const section = page.locator('#ocn-activity')
        const link = section.locator('a[download]')
        assert.equal((await link.innerText()).trim(), lang === 'ru-ru' ? 'Скачать журналы (JSON)' : 'Download logs (JSON)')
        const [download] = await Promise.all([page.waitForEvent('download'), link.click()])
        assert.match(download.suggestedFilename(), /^ocn-updater-\d{8}-\d{6}\.json$/)
        const text = fs.readFileSync(await download.path(), 'utf8')
        assert(!text.includes(token) && !/localhost|127\.0\.0\.1|user_token|\/var\//.test(text))
        const report = JSON.parse(text)
        assert.equal(report.versions.re, '4.1.0.4.RE2')
        assert.equal(report.versions.updater, require('../release.json').packages.find(p => p.code === 'ocn_updater').version)
        assert.equal(report.versions.kit, '0.2.0')
        for (const rows of [report.history, report.errors]) assert(Array.isArray(rows) && rows.length <= 50)
        assert(await section.evaluate(el => el.scrollWidth <= el.clientWidth + 2), 'Monitoring panel overflow')
        await page.mouse.move(0, 0)
        await section.evaluate(el => el.scrollIntoView({ block: 'center' }))
        await section.screenshot({ path: 'ocn/re/build/re9-' + port + '-' + lang + '-' + mode + '.png' })
        console.log('PASS JSON', port, lang, mode)
      }
    }
  } finally {
    await browser.close()
  }
}

inspect().catch(error => {
  console.error(error.message.split('\n')[0].replace(/user_token=[^& ]+/g, 'redacted'))
  process.exitCode = 1
})
