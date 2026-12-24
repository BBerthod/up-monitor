import assert from 'node:assert/strict'
import { test } from 'node:test'
import { actionTypeLabel, effortLabel } from './actionPlan.ts'

test('every action type reads as a sentence, never as a slug', () => {
    assert.equal(actionTypeLabel('affiliate_redirect_broken'), 'Affiliate redirect broken')
    assert.equal(actionTypeLabel('ctr_change'), 'CTR change')
    assert.equal(actionTypeLabel('some_new_type'), 'Some new type')
})

test('effort is said in time, and a value outside the scale stays inside it', () => {
    assert.equal(effortLabel(1), 'Minutes')
    assert.equal(effortLabel(5), 'Several days')
    assert.equal(effortLabel(9), 'Several days')
    assert.equal(effortLabel(0), 'Minutes')
})
