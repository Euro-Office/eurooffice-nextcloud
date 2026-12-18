/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { closeEditor, expectSaved, insertText, openEditor } from '../support/editor.mjs'
import { test } from '../support/fixtures.mjs'

const FORMATS = [
	{ ext: 'docx', entry: 'word/document.xml' },
	{ ext: 'xlsx', entry: 'xl/sharedStrings.xml' },
]

test.describe('Editing', { tag: '@smoke' }, () => {
	test.setTimeout(240_000)

	for (const { ext, entry } of FORMATS) {
		test(`saves a ${ext} back to Nextcloud on close`, async ({ page, account, upload }) => {
			const name = `edit.${ext}`
			const fileId = await upload(`assets/document-templates/new/en-US/new.${ext}`, name)
			const marker = `marker${Date.now()}`

			const frame = await openEditor(page, fileId)
			await insertText(frame, marker)
			await closeEditor(page)

			await expectSaved(page, account.userId, name, entry, marker)
		})
	}
})
