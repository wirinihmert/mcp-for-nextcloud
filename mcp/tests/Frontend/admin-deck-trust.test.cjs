/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
'use strict'
const { test } = require('node:test')
const assert = require('node:assert/strict')
const manifest = require('./AdminManifest.cjs')
const source = manifest.fragment('admin/registration.js') + ';\n' + manifest.fragment('admin/deck-trust/editor.js')
const { mount } = Function('globalThis', source + ';return globalThis.OCA.Mcp.Admin.deckTrust')({})
const row = { id: 5, createdAt: 123, uid: 'alice', displayName: 'Alice <unsafe>', client: { id: 'https://example.test/mcp-client' } }
const rule = { grantId: 5, createdAt: 123, uid: 'alice', clientId: row.client.id, boardId: 9, tools: ['deck_create_card', 'deck_move_card'] }
const off = { revision: 'a'.repeat(64), state: 'off', rule: null }
const on = { revision: 'b'.repeat(64), state: 'configured', rule }
const reply = (data, status = 200) => ({ ok: status === 200, status, json: async () => data })
const event = { preventDefault() {} }

function fixture(fetcher, confirm = () => true) {
	const elements = new Map()
	for (const id of ['form', 'fields', 'current', 'status', 'board', 'selection', 'save', 'disable', 'reload', 'create', 'edit', 'move']) {
		elements.set(id, { value: '', checked: false, disabled: true, hidden: true, textContent: '', listeners: {}, focus() {},
			addEventListener(key, fn) { this.listeners[key] = fn } })
	}
	const doc = { getElementById: id => elements.get(id.replace('mcp-deck-trust-', '')) }
	const translator = (_, message, args) => message.replace(/\{(\w+)\}/g, (original, key) => args?.[key] ?? original)
	return { elements, editor: mount(doc, fetcher, translator, '/api/deck-trust', () => 'csrf', confirm) }
}

test('loads off, selects an exact grant with unchecked operations, saves verified rule with CSRF', async () => {
	const calls = []
	const { elements, editor } = fixture(async (url, options) => { calls.push(options); return reply(calls.length === 1 ? off : on) })
	await editor.ready
	assert.equal(elements.get('save').disabled, true)
	editor.select(row)
	assert.equal(elements.get('form').hidden, false)
	assert.equal(elements.get('board').value, '')
	assert.equal(elements.get('create').checked, false)
	assert.match(elements.get('selection').textContent, /Alice <unsafe>/)
	elements.get('board').value = '9'
	elements.get('create').checked = true
	elements.get('move').checked = true
	await editor.submit(event)
	assert.deepEqual(JSON.parse(calls[1].body), { revision: off.revision, mode: 'deck', rule })
	assert.equal(calls[1].headers.requesttoken, 'csrf')
	assert.equal(calls[1].credentials, 'same-origin')
	assert.equal(elements.get('form').hidden, true)
	assert.match(elements.get('current').textContent, /board 9: Create cards, Move cards within the board/)
	assert.equal(elements.get('disable').disabled, false)
})

test('invalid board and no selected operations never write; canceled confirmation never writes', async () => {
	let calls = 0, questions = 0
	const { elements, editor } = fixture(async () => { calls++; return reply(off) }, () => { questions++; return false })
	await editor.ready
	editor.select(row)
	for (const value of ['0', '1e2', '1.2', '9007199254740992', '']) {
		elements.get('board').value = value
		elements.get('create').checked = true
		await editor.submit(event)
	}
	elements.get('board').value = '9'
	elements.get('create').checked = false
	await editor.submit(event)
	elements.get('create').checked = true
	await editor.submit(event)
	assert.equal(calls, 1)
	assert.equal(questions, 1)
})

test('will not configure another connection until the existing rule is explicitly disabled', async () => {
	const calls = []
	const { elements, editor } = fixture(async (url, options) => { calls.push(options); return reply(calls.length === 1 ? on : { ...off, revision: 'c'.repeat(64) }) })
	await editor.ready
	editor.select({ ...row, id: 6 })
	assert.equal(elements.get('form').hidden, true)
	assert.match(elements.get('status').textContent, /Disable the existing trust rule/)
	editor.select(row)
	assert.equal(elements.get('board').value, '9')
	assert.equal(elements.get('create').checked, true)
	assert.equal(elements.get('edit').checked, false)
	await editor.turnOff()
	assert.deepEqual(JSON.parse(calls[1].body), { revision: on.revision, mode: 'off', rule: null })
	assert.match(elements.get('current').textContent, /Trust mode is off/)
})

test('invalid server state permits disable only; malformed or unavailable response never enables save', async () => {
	const invalid = { ...off, state: 'invalid' }
	const a = fixture(async () => reply(invalid))
	await a.editor.ready
	a.editor.select(row)
	assert.equal(a.elements.get('save').disabled, true)
	assert.equal(a.elements.get('disable').disabled, false)
	for (const response of [reply({}, 503), reply({ ...off, revision: 'bad' }), reply({ ...on, rule: { ...rule, tools: ['deck_delete_card'] } })]) {
		const b = fixture(async () => response)
		await b.editor.ready
		b.editor.select(row)
		assert.equal(b.elements.get('save').disabled, true)
		assert.equal(b.elements.get('disable').disabled, true)
		assert.match(b.elements.get('current').textContent, /unavailable/)
	}
})

test('conflict or inconsistent save reply stays unavailable until explicit reload and never retries', async () => {
	for (const failure of [reply({}, 409), reply({ ...on, rule: { ...rule, boardId: 10 } })]) {
		let calls = 0
		const { elements, editor } = fixture(async () => ++calls === 2 ? failure : reply(off))
		await editor.ready
		editor.select(row)
		elements.get('board').value = '9'
		elements.get('create').checked = true
		elements.get('move').checked = true
		await editor.submit(event)
		assert.equal(calls, 2)
		assert.equal(elements.get('save').disabled, true)
		assert.equal(elements.get('disable').disabled, true)
		await editor.submit(event)
		assert.equal(calls, 2)
		await editor.reload()
		assert.equal(calls, 3)
		assert.equal(elements.get('save').disabled, true)
	}
})

test('personal bundle does not register the administrative trust editor', () => {
	const fs = require('node:fs')
	const path = require('node:path')
	assert.equal(fs.readFileSync(path.join(manifest.app(), 'src/settings.manifest'), 'utf8').includes('deck-trust/editor'), false)
	assert.equal(fs.readFileSync(path.join(manifest.app(), 'js/mcp-personal.js'), 'utf8').includes('/api/deck-trust'), false)
})
