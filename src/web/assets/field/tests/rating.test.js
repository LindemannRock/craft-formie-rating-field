const { readFileSync } = require('node:fs');
const { test, afterEach } = require('node:test');
const assert = require('node:assert/strict');
const { JSDOM } = require('jsdom');

const ratingSource = readFileSync(require.resolve('../src/js/rating.js'), 'utf8');

const openDoms = new Set();
afterEach(() => {
    for (const dom of openDoms) dom.window.close();
    openDoms.clear();
});

function createRating(markup, settings = {}) {
    const dom = new JSDOM(`<!doctype html><html><body>${markup}</body></html>`, {
        runScripts: 'outside-only',
    });
    openDoms.add(dom);
    dom.window.eval(ratingSource);

    const select = dom.window.document.querySelector('select[data-rating]');
    const instance = new dom.window.FormieRating({
        $field: select.parentElement,
        settings,
    });

    return {
        dom,
        instance,
        select,
        container: select.parentElement.querySelector('.fui-rating-field'),
    };
}

function starSelect({ value = '', half = true, type = 'star', min = 0, max = 5, attributes = '' } = {}) {
    const values = type === 'nps'
        ? Array.from({ length: 11 }, (_, index) => index)
        : half
            ? Array.from({ length: ((max - min) * 2) + 1 }, (_, index) => min + (index / 2))
            : Array.from({ length: (max - min) + 1 }, (_, index) => min + index);
    const options = values
        .map(option => `<option value="${option}"${String(option) === String(value) ? ' selected' : ''}>${option} label</option>`)
        .join('');

    return `<div><select id="rating" data-rating="${type}" ${attributes}><option value="">Choose</option>${options}</select></div>`;
}

test('zero is a distinct selectable choice and never fills a star', () => {
    const rating = createRating(starSelect({ value: '3.5' }));
    const stars = [...rating.container.querySelectorAll('.fui-rating-star-item')];
    const zero = rating.container.querySelector('.fui-rating-zero-item');

    assert.equal(stars.length, 5);
    assert.equal(zero.textContent, '0');
    assert.equal(stars[0].querySelector('.star-fill').style.opacity, '1');
    assert.equal(stars[2].querySelector('.star-fill').style.opacity, '1');
    assert.equal(stars[3].querySelector('.star-fill').style.clipPath, 'inset(0 50% 0 0)');
    assert.equal(stars[4].querySelector('.star-fill').style.opacity, '0');

    zero.click();

    assert.equal(rating.select.value, '0');
    assert.equal(zero.classList.contains('fui-rating-selected'), true);
    assert.equal(zero.getAttribute('aria-checked'), 'true');
    assert.equal(
        stars.some(star => star.querySelector('.star-fill').style.opacity === '1'),
        false,
    );
});

test('half-star interaction and redisplay preserve the normalized numeric value', () => {
    const rating = createRating(starSelect());
    const thirdStar = rating.container.querySelectorAll('.fui-rating-star-item')[2];
    thirdStar.querySelector('button').click();

    assert.equal(rating.select.value, '2.5');
    assert.equal(thirdStar.querySelector('.star-fill').style.clipPath, 'inset(0 50% 0 0)');

    const redisplayed = createRating(starSelect({ value: rating.select.value }));
    const redisplayedThirdStar = redisplayed.container.querySelectorAll('.fui-rating-star-item')[2];
    assert.equal(redisplayed.select.value, '2.5');
    assert.equal(redisplayedThirdStar.querySelector('.star-fill').style.opacity, '1');
    assert.equal(redisplayedThirdStar.querySelector('.star-fill').style.clipPath, 'inset(0 50% 0 0)');
});

test('minimum-above-one half ratings keep absolute display without exposing lower choices', () => {
    const rating = createRating(starSelect({ value: '2.5', min: 2 }));
    const stars = [...rating.container.querySelectorAll('.fui-rating-star-item')];

    assert.equal(stars.length, 5);
    assert.equal(stars[0].classList.contains('fui-rating-unavailable'), true);
    assert.equal(stars[0].querySelector('.star-fill').style.opacity, '1');
    assert.equal(stars[1].querySelector('.star-fill').style.opacity, '1');
    assert.equal(stars[2].querySelector('.star-fill').style.clipPath, 'inset(0 50% 0 0)');

    stars[0].click();
    assert.equal(rating.select.value, '2.5');

    stars[1].querySelector('button').click();
    assert.equal(rating.select.value, '2');

    stars[2].querySelector('button').click();
    assert.equal(rating.select.value, '2.5');

    rating.instance.selectRating(rating.select, 1.5, rating.container);
    assert.equal(rating.select.value, '2.5');

    const redisplayed = createRating(starSelect({ value: rating.select.value, min: 2 }));
    const redisplayedStars = redisplayed.container.querySelectorAll('.fui-rating-star-item');
    assert.equal(redisplayedStars[0].querySelector('.star-fill').style.opacity, '1');
    assert.equal(redisplayedStars[1].querySelector('.star-fill').style.opacity, '1');
    assert.equal(redisplayedStars[2].querySelector('.star-fill').style.clipPath, 'inset(0 50% 0 0)');
});

test('whole-star minimums zero, one, and above one retain absolute display and valid choices', () => {
    const zeroMinimum = createRating(starSelect({ value: '0', half: false, min: 0 }));
    const oneMinimum = createRating(starSelect({ value: '1', half: false, min: 1 }));
    const higherMinimum = createRating(starSelect({ value: '3', half: false, min: 2 }));
    const higherStars = [...higherMinimum.container.querySelectorAll('.fui-rating-star-item')];

    assert.equal(zeroMinimum.container.querySelector('.fui-rating-zero-item').getAttribute('aria-checked'), 'true');
    assert.equal(oneMinimum.container.querySelector('.fui-rating-zero-item'), null);
    assert.equal(oneMinimum.container.querySelectorAll('.fui-rating-star-item').length, 5);
    assert.equal(higherStars.length, 5);
    assert.equal(higherStars[0].classList.contains('fui-rating-unavailable'), true);
    assert.equal(higherStars[0].querySelector('.star-fill').style.opacity, '1');
    assert.equal(higherStars[2].querySelector('.star-fill').style.opacity, '1');

    higherStars[0].click();
    assert.equal(higherMinimum.select.value, '3');
    higherStars[1].querySelector('button').click();
    assert.equal(higherMinimum.select.value, '2');
});

test('minimum-one half ratings fall back to the first configured whole value', () => {
    const rating = createRating(starSelect({ value: '1.5', min: 1 }));
    const firstStar = rating.container.querySelector('.fui-rating-star-item');

    assert.equal(firstStar.querySelector('.star-fill').style.opacity, '1');
    assert.equal(rating.container.querySelectorAll('.fui-rating-star-item')[1].querySelector('.star-fill').style.clipPath, 'inset(0 50% 0 0)');

    firstStar.querySelector('button').click();
    assert.equal(rating.select.value, '1');
});

test('whole-star, emoji, and NPS modes keep their configured options', () => {
    const whole = createRating(starSelect({ value: '4', half: false }));
    const emoji = createRating(starSelect({ value: '3', half: false, type: 'emoji' }));
    const nps = createRating(starSelect({ value: '8', type: 'nps' }));

    assert.equal(whole.container.querySelectorAll('.fui-rating-zero-item').length, 1);
    assert.equal(whole.container.querySelectorAll('.fui-rating-star-item').length, 5);
    assert.equal(whole.container.querySelectorAll('.star-fill[style*="opacity: 1"]').length, 4);
    assert.equal(emoji.container.querySelectorAll('.fui-rating-item').length, 6);
    assert.equal(emoji.container.querySelector('[data-value="3"]').getAttribute('aria-checked'), 'true');
    assert.equal(nps.container.querySelectorAll('.fui-rating-item').length, 11);
    assert.equal(nps.container.querySelector('[data-value="8"]').getAttribute('aria-checked'), 'true');
});

test('keyboard and RTL half selection retain configured ordering behavior', () => {
    const keyboard = createRating(starSelect({ value: '0' }));
    keyboard.container.querySelector('[aria-checked="true"]').dispatchEvent(new keyboard.dom.window.KeyboardEvent('keydown', {
        key: 'ArrowRight',
        bubbles: true,
    }));
    assert.equal(keyboard.select.value, '0.5');

    const rtl = createRating(starSelect());
    rtl.dom.window.document.documentElement.dir = 'rtl';
    const thirdStar = [...rtl.container.querySelectorAll('.fui-rating-star-item')]
        .find(item => item.dataset.star === '3');
    thirdStar.querySelector('button').click();

    assert.equal(rtl.select.value, '2.5');
    assert.equal(thirdStar.querySelector('.star-fill').style.clipPath, 'inset(0 0 0 50%)');

    const higherMinimum = createRating(starSelect({ value: '2', min: 2 }));
    higherMinimum.container.querySelector('[aria-checked="true"]').dispatchEvent(new higherMinimum.dom.window.KeyboardEvent('keydown', {
        key: 'ArrowRight',
        bubbles: true,
    }));
    assert.equal(higherMinimum.select.value, '2.5');
    higherMinimum.container.querySelector('[aria-checked="true"]').dispatchEvent(new higherMinimum.dom.window.KeyboardEvent('keydown', {
        key: 'Home',
        bubbles: true,
    }));
    assert.equal(higherMinimum.select.value, '2');
});

test('required, disabled, and selected-label behavior remain attached to the select', () => {
    const required = createRating(starSelect({
        value: '2.5',
        min: 2,
        attributes: 'required data-rating-show-selected="true"',
    }));
    const disabled = createRating(starSelect({
        value: '2',
        min: 2,
        attributes: 'disabled',
    }));

    assert.equal(required.select.required, true);
    assert.equal(required.container.querySelector('.fui-rating-selected-label').textContent, '2.5 label');
    assert.equal(required.select.checkValidity(), true);
    assert.equal(
        [...disabled.container.querySelectorAll('button')].every(item => item.disabled),
        true,
    );

    disabled.container.querySelector('[aria-checked="true"]').dispatchEvent(new disabled.dom.window.KeyboardEvent('keydown', {
        key: 'ArrowRight',
        bubbles: true,
    }));
    assert.equal(disabled.select.value, '2');

    required.instance.selectRating(required.select, 1.5, required.container);
    assert.equal(required.select.value, '2.5');
    assert.equal(required.select.checkValidity(), true);
});

test('emoji labels and single-selection highlighting remain independent', () => {
    const cumulative = createRating(starSelect({
        value: '3',
        half: false,
        type: 'emoji',
        min: 1,
        attributes: 'data-rating-show-selected="true"',
    }));
    const singleWithoutLabel = createRating(starSelect({
        value: '3',
        half: false,
        type: 'emoji',
        min: 1,
        attributes: 'data-single-selection="true"',
    }));
    const singleWithLabel = createRating(starSelect({
        value: '3',
        half: false,
        type: 'emoji',
        min: 1,
        attributes: 'data-single-selection="true" data-rating-show-selected="true"',
    }));

    assert.equal(cumulative.container.querySelector('.fui-rating-selected-label').textContent, '3 label');
    assert.equal(cumulative.container.querySelectorAll('.fui-rating-selected').length, 3);
    assert.equal(singleWithoutLabel.container.querySelector('.fui-rating-selected-label'), null);
    assert.equal(singleWithoutLabel.container.querySelectorAll('.fui-rating-selected').length, 1);
    assert.equal(singleWithLabel.container.querySelector('.fui-rating-selected-label').textContent, '3 label');
    assert.equal(singleWithLabel.container.querySelectorAll('.fui-rating-selected').length, 1);
});

test('packaged controls use field-local names without Craft in RTL', async (t) => {
    const field = options => `<lr-formie-rating>${starSelect(options)}</lr-formie-rating>`;
    const attributes = 'data-rating-label="التقييم" data-rating-stars="{value} نجوم"';
    const markup = [
        field({ attributes, value: '2.5' }),
        field({ attributes: 'aria-label="A &amp; B" data-rating-label="Other" data-rating-stars="&quot;{value}&quot; &lt;stars&gt;"' }),
        field({}),
        field({ attributes, type: 'emoji', half: false }),
        field({ attributes, type: 'nps' }),
    ].join('');
    const dom = new JSDOM(`<html dir="rtl"><body>${markup}</body></html>`, {
        runScripts: 'outside-only',
        pretendToBeVisual: true,
    });
    t.after(() => dom.window.close());
    dom.window.eval(readFileSync(require.resolve('../dist/js/rating.js'), 'utf8'));
    await new Promise(resolve => dom.window.requestAnimationFrame(resolve));

    const [arabic, explicit, fallback, emoji, nps] = dom.window.document.querySelectorAll('[role="radiogroup"]');
    const label = element => element.getAttribute('aria-label');
    const choice = (group, value) => group.querySelector(`[data-value="${value}"]`);
    assert.equal(label(arabic), 'التقييم');
    assert.equal(label(choice(arabic, 2.5)), '2.5 نجوم');
    assert.equal(label(choice(arabic, 0)), '0 label');
    choice(arabic, 2.5).dispatchEvent(new dom.window.KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }));
    assert.equal(arabic.nextElementSibling.value, '3');
    assert.equal(label(choice(arabic, 3)), '3 نجوم');
    assert.equal(label(explicit), 'A & B');
    assert.equal(label(choice(explicit, 3)), '"3" <stars>');
    assert.equal(label(fallback), 'Rating');
    assert.equal(label(choice(fallback, 3)), '3 stars');
    for (const group of [emoji, nps]) {
        assert.equal(label(group), 'التقييم');
        assert.equal(label(choice(group, 0)), '0 label');
    }
});

for (const asset of ['src', 'dist']) {
    function setup(t, options, dir = 'ltr') {
        const fields = options.map((config, index) =>
            starSelect(config).replace('id="rating"', `id="rating${index}" name="rating${index}"`)
        ).join('');
        const dom = new JSDOM(`<html dir="${dir}"><body><button></button><form>${fields}</form></body></html>`, {
            runScripts: 'outside-only',
            pretendToBeVisual: true,
        });
        t.after(() => dom.window.close());
        const { document, FormData } = dom.window;
        const before = document.querySelector('button');
        before.focus();
        dom.window.eval(readFileSync(require.resolve(`../${asset}/js/rating.js`), 'utf8'));
        const changes = [];
        document.querySelector('form').addEventListener('change', event => changes.push(event.target.value));
        const groups = [...document.querySelectorAll('select')].map(select => {
            new dom.window.FormieRating({ $field: select.parentElement });
            return select.previousElementSibling;
        });
        assert.equal(document.activeElement, before);
        assert.deepEqual(changes, []);
        const key = (key, shiftKey = false) => document.activeElement.dispatchEvent(
            new dom.window.KeyboardEvent('keydown', { key, shiftKey, bubbles: true, cancelable: true })
        );
        function check(group, value, focused = true) {
            const select = group.nextElementSibling;
            const radios = [...group.querySelectorAll('[role="radio"]')];
            const values = [...select.options].map(option => option.value).filter(Boolean);
            assert.deepEqual(radios.map(item => item.dataset.value).sort(), [...values].sort());
            assert.equal(group.tabIndex, -1);
            assert.equal(select.tabIndex, -1);
            assert.equal(select.value, value);
            assert.equal(new FormData(select.form).get(select.name), select.disabled ? null : value);
            for (const item of radios) {
                assert.equal(item.getAttribute('aria-checked'), String(item.dataset.value === value));
                const current = item.dataset.value === (value || values[0]);
                assert.equal(item.tabIndex, current && !select.disabled ? 0 : -1);
                assert.equal(item.disabled, select.disabled);
                if (focused && current) assert.equal(document.activeElement, item);
            }
            const label = group.querySelector('.fui-rating-selected-label');
            if (label) assert.equal(label.textContent, value ? value + ' label' : '');
        }
        return { document, groups, changes, key, check };
    }

    test(`${asset} activating after Right cannot revert a whole rating`, t => {
        const { document, groups: [group], key, changes } = setup(t, [{ min: 1, half: false }]);
        group.querySelector('[role="radio"][data-value="4"]').click();
        group.querySelector('[role="radio"][data-value="4"]').focus();
        key('ArrowRight');
        document.activeElement.click();
        assert.equal(group.nextElementSibling.value, '5');
        assert.deepEqual(changes, ['4', '5']);
    });

    for (const dir of ['ltr', 'rtl']) {
        for (const [mode, config] of Object.entries({
            whole: { min: 1, half: false },
            half: { min: 2, value: 3 },
            emoji: { type: 'emoji', half: false, min: 1 },
            single: { type: 'emoji', half: false, min: 1 },
            nps: { type: 'nps' },
        })) {
            test(`${asset} ${dir} ${mode} keeps focus, checked state and submission together`, t => {
                const attributes = `data-rating-show-selected="true" data-single-selection="${mode === 'single'}"`;
                const { document, groups: [group], changes, key, check } = setup(t, [{ ...config, attributes }], dir);
                const first = mode === 'nps' ? '0' : String(config.min);
                const last = mode === 'nps' ? '10' : '5';
                check(group, config.value ? '3' : '', false);
                group.querySelector('[tabindex="0"]').focus();
                if (!config.value) document.activeElement.click();
                check(group, config.value ? '3' : first);
                const next = mode === 'half' ? '3.5' : String(Number(first) + 1);
                for (const [action, value] of [
                    ['ArrowRight', next], ['End', last], ['ArrowDown', first],
                    ['ArrowLeft', last], ['Home', first], ['ArrowUp', last], ['ArrowRight', first],
                ]) {
                    const count = changes.length;
                    assert.equal(key(action), false);
                    check(group, value);
                    // jsdom doesn't synthesize a button click for Space.
                    document.activeElement.click();
                    check(group, value);
                    assert.equal(changes.length, count + 1);
                    if (mode === 'single' || mode === 'emoji' || mode === 'nps') {
                        assert.equal(group.querySelectorAll('.fui-rating-selected').length,
                            mode === 'single' ? 1 : Number(value) - Number(first) + 1);
                    }
                }
                assert.equal(key('Tab'), true);
                assert.equal(key('Tab', true), true);
            });
        }

        for (const [mode, config] of Object.entries({
            whole: { min: 1, half: false },
            half: { min: 2, value: 3 },
            fraction: { min: 2, value: 2.5 },
            zero: { value: 0 },
            emoji: { type: 'emoji', half: false, min: 1 },
            single: { type: 'emoji', half: false, min: 1, value: 2 },
            nps: { type: 'nps' },
        })) {
            test(`${asset} ${dir} reset restores ${mode} display and focus entry silently`, async t => {
                const attributes = `required data-rating-show-selected="true" data-single-selection="${mode === 'single'}"`;
                const { document, groups: [group], changes, key, check } = setup(t, [{ ...config, attributes }], dir);
                const select = group.nextElementSibling;
                const expected = String(config.value ?? '');
                const outside = document.querySelector('button');
                const paint = () => [...group.querySelectorAll('.fui-rating-selected')].map(item =>
                    [item.dataset.star ?? item.dataset.value, item.querySelector('.star-fill')?.style.clipPath]
                );
                const initial = paint();
                for (let round = 1; round <= 2; round++) {
                    group.querySelector('[tabindex="0"]').focus();
                    key('End');
                    outside.focus();
                    select.form.reset();
                    select.form.dispatchEvent(new document.defaultView.CustomEvent('formie:state:reset'));
                    await new Promise(resolve => document.defaultView.requestAnimationFrame(resolve));
                    assert.equal(document.activeElement, outside);
                    check(group, expected, false);
                    assert.deepEqual(paint(), initial);
                    assert.equal(select.checkValidity(), expected !== '');
                    select.focus();
                    check(group, expected);
                    assert.equal(changes.length, round);
                }
            });
        }

        test(`${asset} ${dir} reset respects cancellation and only updates its own ratings`, async t => {
            const { document, groups: [first, second], check, changes } = setup(t, [{}, { value: 2 }], dir);
            const form = document.querySelector('form');
            const other = document.body.appendChild(document.createElement('form'));
            other.innerHTML = starSelect({ attributes: 'name="other"' });
            new document.defaultView.FormieRating({ $field: other });
            const third = other.querySelector('.fui-rating-field');
            for (const group of [first, second, third]) group.querySelector('[data-value="4"]').click();
            const preview = first.querySelector('[data-value="4.5"]');
            preview.dispatchEvent(new document.defaultView.MouseEvent('mousemove'));
            const fill = preview.closest('.fui-rating-star-item').querySelector('.star-fill');
            assert.equal(fill.style.opacity, '1');
            form.addEventListener('reset', event => event.preventDefault(), { once: true });
            form.reset();
            await new Promise(resolve => document.defaultView.requestAnimationFrame(resolve));
            assert.equal(fill.style.opacity, '1');
            check(first, '4', false);
            check(second, '4', false);
            check(third, '4');
            form.reset();
            await new Promise(resolve => document.defaultView.requestAnimationFrame(resolve));
            assert.equal(fill.style.opacity, '0');
            check(first, '', false);
            check(second, '2', false);
            check(third, '4');
            assert.deepEqual(changes, ['4', '4']);
        });

        test(`${asset} ${dir} half preview preserves zero and required focus stays local`, t => {
            const { groups: [group, other, disabled], check, changes, document } = setup(t, [
                { attributes: 'required data-rating-show-selected="true" data-rating-stars="{value} نجوم"' },
                { min: 1, value: 2.5 }, { attributes: 'disabled', value: 2 },
            ], dir);
            check(other, '2.5', false);
            check(disabled, '2', false);
            disabled.querySelector('button').click();
            const select = group.nextElementSibling;
            assert.equal(select.checkValidity(), false);
            select.focus();
            check(group, '');
            document.activeElement.click();
            assert.equal(select.checkValidity(), true);
            const half = group.querySelector('[role="radio"][data-value="2.5"]');
            assert.equal(half.getAttribute('aria-label'), '2.5 نجوم');
            half.dispatchEvent(new document.defaultView.MouseEvent('mousemove', { bubbles: true }));
            check(group, '0');
            const fill = half.closest('.fui-rating-star-item').querySelector('.star-fill');
            assert.equal(fill.style.opacity, '1');
            group.dispatchEvent(new document.defaultView.MouseEvent('mouseleave'));
            assert.equal(fill.style.opacity, '0');
            half.click();
            check(group, '2.5');
            check(other, '2.5', false);
            check(disabled, '2', false);
            assert.deepEqual(changes, ['0', '2.5']);
        });
    }
}
