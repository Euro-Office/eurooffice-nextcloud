/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { readFile } from 'node:fs/promises'
import { closeEditor, download, expectSaved, insertText, listFiles, openEditor } from '../support/editor.mjs'
import { expect, test } from '../support/fixtures.mjs'

test.describe('Stale editor session', { tag: '@smoke' }, () => {
	test.setTimeout(240_000)

	test('keeps a file written during the session and saves the edit as a conflict copy', async ({ page, account, upload }) => {
		const fileId = await upload('assets/document-templates/new/en-US/new.docx', 'stale.docx')
		const marker = `marker${Date.now()}`

		const frame = await openEditor(page, fileId)
		await insertText(frame, marker)
		// A sync client uploads another version while the editor is open.
		const external = await readFile(new URL('../../assets/document-templates/sample/sample.docx', import.meta.url))
		await page.request.put(`../remote.php/dav/files/${account.userId}/stale.docx`, { data: external, failOnStatusCode: true })
		await closeEditor(page)

		let copy
		await expect.poll(async () => {
			copy = (await listFiles(page, account.userId)).find((name) => /^stale \(conflicted copy \d{4}-\d\d-\d\d \d{6}\)\.docx$/.test(name))
			return copy
		}, { timeout: 90_000 }).toBeTruthy()
		await expectSaved(page, account.userId, copy, 'word/document.xml', marker)
		expect((await download(page, account.userId, 'stale.docx')).equals(external)).toBe(true)
	})
})
