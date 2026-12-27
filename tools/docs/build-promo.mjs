// Builds docs/promo/AssetTrack_Presentatie.pdf and AssetTrack_Folder.pdf from the HTML next to them.
// The pictures come from the user guide (docs/handleiding/img), so run "npm run screenshots" first.
import { chromium } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync, rmSync } from 'node:fs';
import { fileURLToPath, pathToFileURL } from 'node:url';

const promo = fileURLToPath(new URL('../../docs/promo/', import.meta.url));
const shots = fileURLToPath(new URL('../../docs/handleiding/img/', import.meta.url));
// Cut away the menu, margins and empty space, so that the text stays readable: width x height + x + y
const CROP = {
  '45-inventarisatie-resultaat': '1900x1190+130+110',
  default: '1900x1240+130+110', '47-uitleen': '1900x660+130+110', '50-melding': '1900x850+130+110',
  '23-kennisbank-artikel': '1900x560+130+110', '18-labels-voorbeeld': '1090x1130+530+90', '51-scannen-labelen': '780x2200+0+0',
};
mkdirSync(promo + 'img', { recursive: true });
const browser = await chromium.launch();
for (const [source, target] of [['presentatie', 'AssetTrack_Presentatie'], ['folder', 'AssetTrack_Folder']]) {
  for (const [, name] of readFileSync(`${promo}${source}.html`, 'utf8').matchAll(/src="img\/([\w-]+)\.jpg"/g)) {
    execFileSync('convert', [`${shots}${name}.png`, '-crop', CROP[name] ?? CROP.default, '+repage', '-resize', '1700x', '-quality', '86', `${promo}img/${name}.jpg`]);
  }
  const page = await browser.newPage();
  await page.goto(pathToFileURL(`${promo}${source}.html`).href, { waitUntil: 'networkidle' });
  await page.evaluate(() => document.fonts.ready);
  await page.pdf({ path: `${promo}${target}.pdf`, preferCSSPageSize: true, printBackground: true });
  console.log(`${target}.pdf`);
}
await browser.close();
rmSync(promo + 'img', { recursive: true });
