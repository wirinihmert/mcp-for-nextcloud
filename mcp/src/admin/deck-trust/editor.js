/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
(function (scope, admin) {
	'use strict'
	const labels = {
		deck_create_card: 'Create cards', deck_edit_card: 'Edit card title and description', deck_move_card: 'Move cards within the board',
	}
	const validId = value => Number.isSafeInteger(value) && value > 0
	function validIdentity(value) {
		return !!value && validId(value.grantId) && validId(value.createdAt) && typeof value.uid === 'string' && value.uid.trim() !== ''
			&& typeof value.clientId === 'string' && value.clientId.trim() !== ''
	}
	function validRule(value) {
		return validIdentity(value) && validId(value.boardId) && Array.isArray(value.tools) && value.tools.length > 0
			&& new Set(value.tools).size === value.tools.length && value.tools.every(tool => Object.hasOwn(labels, tool))
	}
	function sameIdentity(a, b) {
		return !!a && !!b && ['grantId', 'createdAt', 'uid', 'clientId'].every(key => a[key] === b[key])
	}
	function validState(value) {
		return !!value && typeof value.revision === 'string' && /^[a-f0-9]{64}$/.test(value.revision)
			&& (value.state === 'configured' ? validRule(value.rule) : ['off', 'invalid'].includes(value.state) && value.rule === null)
	}

	/** Mount only inside the administrator's connections panel. Never infer off from a failed response. */
	function mount(doc, fetcher, translate, url, token, confirmChange) {
		const get = id => doc.getElementById('mcp-deck-trust-' + id)
		const form = get('form')
		if (!form) return null
		const fields = get('fields'), current = get('current'), status = get('status'), board = get('board')
		const selected = get('selection'), save = get('save'), disable = get('disable'), reloadButton = get('reload')
		const toggles = { deck_create_card: get('create'), deck_edit_card: get('edit'), deck_move_card: get('move') }
		const t = (app, text, args) => translate(app, text, args, undefined, { escape: false })
		let data = null, connection = null, busy = false
		function render() {
			const canEdit = !!data && data.state !== 'invalid' && !!connection && (!data.rule || sameIdentity(data.rule, connection))
			fields.disabled = busy || !canEdit
			save.disabled = fields.disabled
			disable.disabled = busy || !data || data.state === 'off'
			reloadButton.disabled = busy
			if (!data) { current.textContent = t('mcp', 'Trust settings unavailable.'); return }
			if (data.state === 'off') current.textContent = t('mcp', 'Trust mode is off. Select a connection above to configure it.')
			if (data.state === 'invalid') current.textContent = t('mcp', 'Invalid trust settings. Direct execution is refused. Disable the rule before configuring it again.')
			if (data.state === 'configured') current.textContent = t('mcp', 'Configured for {user} · {client} · board {board}: {operations}', {
				user: data.rule.uid, client: data.rule.clientId, board: data.rule.boardId, operations: data.rule.tools.map(tool => t('mcp', labels[tool])).join(', '),
			})
		}
		async function exchange(method, payload) {
			const options = { method, credentials: 'same-origin', headers: { Accept: 'application/json', requesttoken: token() } }
			if (payload) { options.headers['Content-Type'] = 'application/json'; options.body = JSON.stringify(payload) }
			const response = await fetcher(url, options)
			if (!response.ok) throw Object.assign(new Error('request'), { status: response.status })
			const state = await response.json()
			if (!validState(state)) throw new Error('invalid response')
			return state
		}
		function clearSelection() {
			connection = null
			form.hidden = true
		}
		async function reload() {
			if (busy) return
			busy = true; data = null; clearSelection(); render()
			status.textContent = t('mcp', 'Loading…')
			try { data = await exchange('GET'); status.textContent = '' }
			catch (_) { status.textContent = t('mcp', 'Could not load trust settings. Reload before making changes.') }
			finally { busy = false; render() }
		}
		function select(row) {
			if (busy || !data) return
			const identity = { grantId: row.id, createdAt: row.createdAt, uid: row.uid, clientId: row.client?.id }
			if (!validIdentity(identity)) return
			if (data.state === 'invalid' || (data.rule && !sameIdentity(data.rule, identity))) {
				clearSelection(); render(); status.textContent = t('mcp', 'Disable the existing trust rule before selecting another connection.'); return
			}
			connection = identity
			form.hidden = false
			selected.textContent = t('mcp', 'Selected: {user} · {client}', { user: row.displayName + ' (' + identity.uid + ')', client: identity.clientId })
			board.value = data.rule ? String(data.rule.boardId) : ''
			for (const [tool, input] of Object.entries(toggles)) input.checked = !!data.rule?.tools.includes(tool)
			status.textContent = ''
			render(); board.focus()
		}
		async function persist(mode, rule) {
			if (busy || !data) return
			const previous = data.revision
			busy = true; render()
			status.textContent = t('mcp', 'Saving trust settings…')
			try {
				const reply = await exchange('PUT', { revision: previous, mode, rule })
				if (reply.revision === previous || (mode === 'off' ? reply.state !== 'off' : reply.state !== 'configured'
					|| !sameIdentity(reply.rule, rule) || reply.rule.boardId !== rule.boardId || JSON.stringify(reply.rule.tools) !== JSON.stringify(rule.tools))) throw new Error('unverified response')
				data = reply; clearSelection(); status.textContent = t('mcp', 'Trust settings saved.')
			} catch (error) {
				data = null
				status.textContent = error.status === 409 ? t('mcp', 'Trust settings or the connection changed. Reload before trying again.')
					: t('mcp', 'Could not verify the saved trust settings. Reload before relying on them.')
			} finally { busy = false; render() }
		}
		async function submit(event) {
			event.preventDefault()
			if (busy || !data || !connection || fields.disabled) return
			const id = Number(board.value)
			const tools = Object.keys(toggles).filter(tool => toggles[tool].checked)
			if (!/^[1-9][0-9]*$/.test(board.value) || !validId(id) || tools.length === 0) {
				status.textContent = t('mcp', 'Enter a positive board ID and select at least one operation.'); return
			}
			if (!confirmChange(t('mcp', 'Allow the selected operations without the MCP plan confirmation for this connection and board? Client approvals remain unchanged.'))) return
			await persist('deck', { ...connection, boardId: id, tools })
		}
		async function turnOff() {
			if (disable.disabled || !confirmChange(t('mcp', 'Disable the configured trust rule? Future writes use the regular confirmation flow.'))) return
			await persist('off', null)
		}
		form.addEventListener('submit', submit)
		disable.addEventListener('click', turnOff)
		reloadButton.addEventListener('click', reload)
		const ready = reload()
		return { ready, reload, select, submit, turnOff }
	}
	admin.deckTrust = { mount }
	if (scope.document) admin.deckTrust.editor = mount(scope.document, scope.fetch.bind(scope), scope.t,
		scope.OC.generateUrl('/apps/mcp/api/deck-trust'), () => scope.OC.requestToken, question => scope.confirm(question))
})((globalThis.window || globalThis), (globalThis.window || globalThis).OCA.Mcp.Admin)
