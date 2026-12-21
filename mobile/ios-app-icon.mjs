import { readdir } from 'node:fs/promises';
import { execFile } from 'node:child_process';
import { copyFile, readFile, writeFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';

const resize = promisify(execFile);
const source = fileURLToPath(new URL('./ios-assets/AppIcon.png', import.meta.url));
const directory = 'ios/App/App/Assets.xcassets/AppIcon.appiconset';

export async function configureIosAppIcon() {
  const splash = directory + '/../Splash.imageset';
  for (const file of await readdir(splash).catch(error => { if (error.code === 'ENOENT') return []; throw error; })) {
    if (/^splash-2732x2732(-[12])?[.]png$/.test(file)) {
      await copyFile(new URL('./ios-assets/Splash.png', import.meta.url), splash + '/' + file);
    }
  }
  const slots = {
    iphone: [[20, 2, 3], [29, 2, 3], [40, 2, 3], [60, 2, 3]],
    ipad: [[20, 1, 2], [29, 1, 2], [40, 1, 2], [76, 1, 2], [83.5, 2]]
  };
  const catalogPath = directory + '/Contents.json';
  const catalog = JSON.parse(await readFile(catalogPath, 'utf8'));
  const images = [];
  const sizes = new Set();

  for (const [idiom, definitions] of Object.entries(slots)) {
    for (const [points, ...scales] of definitions) {
      for (const scale of scales) {
        const pixels = points * scale;
        sizes.add(pixels);
        images.push({
          filename: `BoshCharge-${pixels}.png`,
          idiom,
          size: `${points}x${points}`,
          scale: `${scale}x`
        });
      }
    }
  }

  // Include the small notification artwork explicitly in the primary icon set.
  for (const pixels of sizes) {
    const dimension = String(pixels);
    await resize('/usr/bin/sips', [
      '-z', dimension, dimension, source, '--out', `${directory}/BoshCharge-${pixels}.png`
    ]);
  }
  await copyFile(source, directory + '/BoshCharge-1024.png');
  images.push({ filename: 'BoshCharge-1024.png', idiom: 'ios-marketing', size: '1024x1024', scale: '1x' });
  await writeFile(catalogPath, JSON.stringify({ ...catalog, images }, null, 2) + '\n');
}
