const {test} = require('node:test');
const assert = require('node:assert/strict');
require('../../resources/js/nfse-moeda.js');

test('percentual zero permanece visível e difere de campo sem configuração', () => {
    assert.equal(NfseMoeda.texto('0.00'), '0,00');
    assert.equal(NfseMoeda.canonico('0,00'), '0.00');
    assert.equal(NfseMoeda.mascara('', '0'), '0,00');
    assert.equal(NfseMoeda.texto(''), '');
    assert.equal(NfseMoeda.canonico(''), '');
    assert.equal(NfseMoeda.texto('1234.56'), '1.234,56');
    assert.equal(NfseMoeda.canonico('1.234,56'), '1234.56');
});
