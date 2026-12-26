/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import axios from '@nextcloud/axios'
import { announceSavedFile } from './savedFile.js'

vi.mock('@nextcloud/axios', () => ({ default: { post: vi.fn() } }))
vi.mock('@nextcloud/moment', () => ({ default: {} }))
vi.mock('./savedFile.js', () => ({ announceSavedFile: vi.fn() }))
vi.mock('./smartpicker.js', () => ({}))

const target = { name: 'letter.docx', dir: '/Letters', url: 'https://office.example.com/file' }
const flush = () => new Promise(resolve => setTimeout(resolve))

describe('editorSaveAs', () => {
	beforeAll(async () => {
		globalThis.OCA = {}
		globalThis.OC = { generateUrl: url => '/' + url }
		globalThis.t = (app, text) => text
		await import('./editor.js')
	})

	beforeEach(() => {
		axios.post.mockReset()
		OCA.Eurooffice.showMessage = vi.fn()
		announceSavedFile.mockReset()
		vi.spyOn(console, 'error').mockReset()
	})

	it('tells which file was saved, with the name the server chose', async () => {
		axios.post.mockResolvedValue({ data: { name: 'letter (2).docx' } })
		OCA.Eurooffice.editorSaveAs(target)
		await flush()

		expect(OCA.Eurooffice.showMessage).toHaveBeenCalledWith('File saved (letter (2).docx)')
		expect(announceSavedFile).toHaveBeenCalledExactlyOnceWith({ dir: '/Letters', name: 'letter (2).docx', replaced: false })
	})

	it('tells when an existing file was replaced', async () => {
		axios.post.mockResolvedValue({ data: { id: 7, name: 'letter.docx' } })
		OCA.Eurooffice.editorSaveAs({ ...target, replaceId: '7' })
		await flush()

		expect(axios.post.mock.calls[0][1].replaceId).toBe('7')
		expect(announceSavedFile.mock.calls[0][0].replaced).toBe(true)
	})

	it('tells when the chosen file was gone and a new one was created', async () => {
		axios.post.mockResolvedValue({ data: { id: 8, name: 'letter.docx' } })
		OCA.Eurooffice.editorSaveAs({ ...target, replaceId: '7' })
		await flush()

		expect(announceSavedFile.mock.calls[0][0].replaced).toBe(false)
	})

	it('shows the whole name, also when it looks like HTML', async () => {
		const name = 'R&D &lt; <b>draft<img src="x">.docx'
		axios.post.mockResolvedValue({ data: { name } })
		OCA.Eurooffice.editorSaveAs(target)
		await flush()

		// The way the message box gets its text
		const box = document.createElement('div')
		box.innerHTML = OCA.Eurooffice.showMessage.mock.calls[0][0]
		expect(box.children).toHaveLength(0)
		expect(box.textContent).toBe(`File saved (${name})`)
		expect(announceSavedFile.mock.calls[0][0].name).toBe(name)
	})

	it('shows the reason when the server refuses', async () => {
		axios.post.mockResolvedValue({ data: { error: 'Download failed' } })
		OCA.Eurooffice.editorSaveAs(target)
		await flush()

		expect(OCA.Eurooffice.showMessage).toHaveBeenCalledExactlyOnceWith('Download failed', 'error')
		expect(announceSavedFile).not.toHaveBeenCalled()
	})

	it('shows an error when the request itself fails', async () => {
		axios.post.mockRejectedValue(new Error('Network Error'))
		OCA.Eurooffice.editorSaveAs(target)
		await flush()

		expect(OCA.Eurooffice.showMessage).toHaveBeenCalledExactlyOnceWith('Can\'t create file', 'error')
	})
})
