import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { after, before, test } from 'node:test';
import { chromium } from 'playwright-core';

const origin = 'http://card.localhost';

function dashboard() {
    return execFileSync('php', ['-r', String.raw`
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        app(Illuminate\Foundation\Vite::class)->useHotFile('tests/no-hot-file');
        view()->share('errors', new Illuminate\Support\ViewErrorBag());
        echo view('dashboard', ['passkeys' => collect()])->render();
    `], {
        env: {
            ...process.env, APP_ENV: 'testing', APP_URL: origin, ASSET_URL: origin,
            DB_DATABASE: ':memory:', SESSION_DRIVER: 'array', CACHE_DRIVER: 'array',
        },
        encoding: 'utf8',
    });
}

// A red top-left corner makes clockwise and counterclockwise turns distinguishable.
async function fixture(page, type) {
    const data = await page.evaluate(type => {
        const canvas = document.createElement('canvas');
        canvas.width = 120;
        canvas.height = 72;
        const context = canvas.getContext('2d');
        if (type === 'image/jpeg') {
            context.fillStyle = 'blue';
            context.fillRect(0, 0, 120, 72);
        }
        context.fillStyle = 'red';
        context.fillRect(0, 0, 24, 24);
        return canvas.toDataURL(type).split(',')[1];
    }, type);
    return Buffer.from(data, 'base64');
}

async function cameraJpeg(page) {
    const jpeg = await fixture(page, 'image/jpeg');
    // JPEG APP1 segment with EXIF Orientation = 6 (90 degrees clockwise).
    const exif = Buffer.from('ffe100224578696600004d4d002a00000008000101120003000000010006000000000000', 'hex');
    return Buffer.concat([jpeg.subarray(0, 2), exif, jpeg.subarray(2)]);
}

function orientation(canvas) {
    const { width, height } = canvas;
    const context = canvas.getContext('2d');
    const corners = [[10, 10], [width - 10, 10], [10, height - 10], [width - 10, height - 10]];
    return [width, height, corners.findIndex(([x, y]) => context.getImageData(x, y, 1, 1).data[0] > 200)];
}

const html = dashboard();
const asset = JSON.parse(readFileSync('public/build/manifest.json'))['resources/js/app.js'].file;
let browser;
before(async () => {
    browser = await chromium.launch({ channel: process.env.CHROME_CHANNEL || 'chrome' });
});
after(() => browser?.close());

async function openDashboard(t) {
    const page = await browser.newPage({ viewport: { width: 390, height: 850 } });
    t.after(() => page.close());
    page.setDefaultTimeout(5000);
    await page.route('**/*', route => {
        const url = route.request().url();
        if (url === origin + '/dashboard') return route.fulfill({ body: html, contentType: 'text/html' });
        if (url === origin + '/build/' + asset) return route.fulfill({ path: 'public/build/' + asset });
        if (url === origin + '/analyze') return route.fulfill({ status: 200, contentType: 'text/html', body: 'OK' });
        return route.abort();
    });
    await page.goto(origin + '/dashboard');
    const front = page.getByRole('group', { name: '表面' });
    const back = page.getByRole('group', { name: '裏面' });
    return { page, front, back };
}

async function submitPhotos(page) {
    const [post] = await Promise.all([
        page.waitForRequest(origin + '/analyze'),
        page.getByText('解析する', { exact: true }).click(),
    ]);
    return new Response(post.postDataBuffer(), { headers: post.headers() }).formData();
}

async function uploadedCanvas(page, file) {
    const bytes = new Uint8Array(await file.arrayBuffer());
    assert.equal(Buffer.from(bytes).includes('Exif\0\0'), false);
    return page.evaluateHandle(async bytes => {
        const bitmap = await createImageBitmap(new Blob([bytes]));
        const canvas = new OffscreenCanvas(bitmap.width, bitmap.height);
        canvas.getContext('2d').drawImage(bitmap, 0, 0);
        return canvas;
    }, bytes);
}

test('camera and dropped photos are uploaded in their independent preview orientations', async t => {
    const { page, front, back } = await openDashboard(t);
    const camera = await cameraJpeg(page);
    const [chooser] = await Promise.all([
        page.waitForEvent('filechooser'),
        front.getByText('カメラで撮影').click(),
    ]);
    assert.equal(await chooser.element().getAttribute('capture'), 'environment');
    await chooser.setFiles({ name: 'camera.jpg', mimeType: 'image/jpeg', buffer: camera });
    await front.locator('canvas').waitFor();
    assert.deepEqual(await front.locator('canvas').evaluate(orientation), [72, 120, 1]);
    await front.getByText('左に90°回転').click();

    await page.setViewportSize({ width: 1280, height: 850 });
    await back.locator('.dropzone').waitFor();
    await back.locator('.dropzone').evaluate((target, bytes) => {
        const dataTransfer = new DataTransfer();
        dataTransfer.items.add(new File([bytes], 'back.png', { type: 'image/png' }));
        target.dispatchEvent(new DragEvent('drop', { dataTransfer, bubbles: true }));
    }, new Uint8Array(await fixture(page, 'image/png')));
    await back.getByText('右に90°回転').click();

    const expected = { front: [120, 72, 0], back: [72, 120, 1] };
    assert.deepEqual(await front.locator('canvas').evaluate(orientation), expected.front);
    assert.deepEqual(await back.locator('canvas').evaluate(orientation), expected.back);
    const fields = await submitPhotos(page);
    for (const side of ['front', 'back']) {
        assert.equal(fields.getAll(side).length, 1);
        const uploaded = await uploadedCanvas(page, fields.get(side));
        assert.deepEqual(await uploaded.evaluate(orientation), expected[side]);
    }
});

test('the image bytes determine EXIF handling, transparency and multipart format', async t => {
    const { page, front, back } = await openDashboard(t);
    await front.locator('input').setInputFiles({
        name: 'camera.png', mimeType: 'image/png', buffer: await cameraJpeg(page),
    });
    await front.locator('canvas').waitFor();
    assert.deepEqual(await front.locator('canvas').evaluate(orientation), [72, 120, 1]);
    await back.locator('input').setInputFiles({
        name: 'transparent.jpg', mimeType: 'image/jpeg', buffer: await fixture(page, 'image/png'),
    });
    await back.getByText('左に90°回転').click();
    const fields = await submitPhotos(page);
    const jpeg = fields.get('front');
    const png = fields.get('back');
    assert.equal(jpeg.type, 'image/jpeg');
    assert.match(jpeg.name, /\.jpe?g$/i);
    assert.deepEqual(await (await uploadedCanvas(page, jpeg)).evaluate(orientation), [72, 120, 1]);
    assert.equal(png.type, 'image/png');
    assert.match(png.name, /\.png$/i);
    const rotated = await uploadedCanvas(page, png);
    assert.deepEqual(await rotated.evaluate(orientation), [72, 120, 2]);
    assert.equal(await rotated.evaluate(c => c.getContext('2d').getImageData(10, 10, 1, 1).data[3]), 0);
});

test('valid JPEGs with nonstandard and generic MIME types retain their original bytes', async t => {
    const { page, front, back } = await openDashboard(t);
    const buffer = await fixture(page, 'image/jpeg');
    await front.locator('input').setInputFiles({ name: 'camera.JPG', mimeType: 'image/jpg', buffer });
    await back.locator('input').setInputFiles({ name: 'scan.jpeg', mimeType: 'application/octet-stream', buffer });
    await Promise.all([front.locator('canvas').waitFor(), back.locator('canvas').waitFor()]);
    const fields = await submitPhotos(page);
    for (const side of ['front', 'back']) {
        const file = fields.get(side);
        assert.equal(file.type, 'image/jpeg');
        assert.deepEqual(Buffer.from(await file.arrayBuffer()), buffer);
    }
});

test('a GIF disguised as a JPEG is rejected before rotation', async t => {
    const { page, front } = await openDashboard(t);
    await front.locator('input').setInputFiles({
        name: 'fake.jpg', mimeType: 'image/jpeg',
        buffer: Buffer.from('R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==', 'base64'),
    });
    await front.getByText(/JPGまたはPNG/).waitFor();
    assert(await front.locator('canvas').isHidden());
    assert(await page.getByText('解析する', { exact: true }).isDisabled());
});

test('cancelling an oversized encode prevents further conversions and submission', async t => {
    const { page, front } = await openDashboard(t);
    await front.locator('input').setInputFiles({
        name: 'card.jpg', mimeType: 'image/jpeg', buffer: await fixture(page, 'image/jpeg'),
    });
    await front.getByText('右に90°回転').click();
    const posts = [];
    page.on('request', request => {
        if (request.method() === 'POST') posts.push(request.url());
    });
    await page.evaluate(() => {
        // Hold the first encode until the UI has cancelled, then force the size retry path.
        const encode = HTMLCanvasElement.prototype.toBlob;
        window.encodeCalls = 0;
        HTMLCanvasElement.prototype.toBlob = function (callback, type, quality) {
            if (++window.encodeCalls > 1) return encode.call(this, callback, type, quality);
            window.finishEncode = () => callback(new Blob([new Uint8Array(4 * 1024 * 1024 + 1)], { type }));
        };
    });
    await page.getByText('解析する', { exact: true }).click();
    await page.waitForFunction(() => Boolean(window.finishEncode));
    const dialog = page.getByRole('dialog', { name: '処理状況' });
    assert.equal((await dialog.locator('p').textContent()).trim(), '解析中...');
    await page.getByText('キャンセル').click();
    assert(await dialog.isHidden());
    await page.evaluate(() => window.finishEncode());
    assert.equal(await page.evaluate(() => window.encodeCalls), 1);
    assert.deepEqual(posts, []);
    assert.deepEqual(await front.locator('canvas').evaluate(orientation), [72, 120, 1]);
    const fields = await submitPhotos(page);
    assert.equal(posts.length, 1);
    assert.equal(fields.get('front').type, 'image/jpeg');
});
