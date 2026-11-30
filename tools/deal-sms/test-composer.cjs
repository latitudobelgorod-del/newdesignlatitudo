const assert = require('node:assert/strict');
const { count } = require('../../local/apps/deal-sms/composer.js');
const cases = [
    ['', 0, 0, 'GSM-7'], ['   \n', 0, 0, 'GSM-7'], ['Hello', 5, 1, 'GSM-7'],
    ['A'.repeat(160), 160, 1, 'GSM-7'], ['A'.repeat(161), 161, 2, 'GSM-7'],
    ['A'.repeat(306), 306, 2, 'GSM-7'], ['A'.repeat(307), 307, 3, 'GSM-7'],
    ['Я'.repeat(70), 70, 1, 'Unicode'], ['Я'.repeat(71), 71, 2, 'Unicode'],
    ['Я'.repeat(134), 134, 2, 'Unicode'], ['Я'.repeat(135), 135, 3, 'Unicode'],
    ['^'.repeat(80), 80, 1, 'GSM-7'], ['^'.repeat(81), 81, 2, 'GSM-7'],
    ['^'.repeat(153), 153, 3, 'GSM-7'], // ESC extension pair cannot cross segment boundary.
    ['😀'.repeat(35), 35, 1, 'Unicode'], ['😀'.repeat(36), 36, 2, 'Unicode'],
    ['😀'.repeat(67), 67, 3, 'Unicode'], // Surrogate pair cannot cross segment boundary.
    ['a'.repeat(70) + '“', 71, 2, 'Unicode'], ['LATITUDO\nTG https://t.me/latitudo', 33, 1, 'GSM-7'],
];
for (const [text, characters, parts, encoding] of cases) {
    const actual = count(text);
    assert.deepEqual([actual.characters, actual.parts, actual.encoding], [characters, parts, encoding]);
}
assert.equal(count('  a\r\nb  ').text, 'a\nb');
assert.equal(count('€{}[]~|\\^').units, 18);
assert.equal(count('👨‍👩‍👧‍👦').units, 11);
assert.equal(count('Я'.repeat(1000)).parts, 15);
assert.equal(count('😀'.repeat(1000)).characters, 1000);
console.log('PASS: 24 encoding, length, whitespace and segment boundary checks.');
