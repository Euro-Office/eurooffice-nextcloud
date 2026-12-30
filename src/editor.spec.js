/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import axios from '@nextcloud/axios'

vi.mock('@nextcloud/axios', () => ({ default: { post: vi.fn() } }))
vi.mock('@nextcloud/moment', () => ({ default: {} }))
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
		OCA.Eurooffice.inframe = false
		OCA.Eurooffice.showMessage = vi.fn()
		vi.spyOn(window.parent, 'postMessage').mockReset()
		vi.spyOn(console, 'error').mockReset()
	})

	it('tells the page around the frame which file was saved, with the name the server chose', async () => {
		OCA.Eurooffice.inframe = true
		axios.post.mockResolvedValue({ data: { name: 'letter (2).docx' } })
		OCA.Eurooffice.editorSaveAs(target)
		await flush()

		expect(OCA.Eurooffice.showMessage).toHaveBeenCalledWith('File saved (letter (2).docx)')
		expect(window.parent.postMessage).toHaveBeenCalledWith({
			method: 'onFileSavedAs',
			param: { dir: '/Letters', name: 'letter (2).docx' },
		}, '*')
	})

	it('shows the whole name, also when it looks like HTML', async () => {
		const name = 'R&D &lt; <b>draft<img src="x">.docx'
		OCA.Eurooffice.inframe = true
		axios.post.mockResolvedValue({ data: { name } })
		OCA.Eurooffice.editorSaveAs(target)
		await flush()

		// The way the message box gets its text
		const box = document.createElement('div')
		box.innerHTML = OCA.Eurooffice.showMessage.mock.calls[0][0]
		expect(box.children).toHaveLength(0)
		expect(box.textContent).toBe(`File saved (${name})`)
		expect(window.parent.postMessage.mock.calls[0][0].param.name).toBe(name)
	})

	it('has no file list to update on its own page', async () => {
		axios.post.mockResolvedValue({ data: { name: 'letter.docx' } })
		OCA.Eurooffice.editorSaveAs(target)
		await flush()

		expect(OCA.Eurooffice.showMessage).toHaveBeenCalledOnce()
		expect(window.parent.postMessage).not.toHaveBeenCalled()
	})

	it('shows the reason when the server refuses', async () => {
		OCA.Eurooffice.inframe = true
		axios.post.mockResolvedValue({ data: { error: 'Download failed' } })
		OCA.Eurooffice.editorSaveAs(target)
		await flush()

		expect(OCA.Eurooffice.showMessage).toHaveBeenCalledExactlyOnceWith('Download failed', 'error')
		expect(window.parent.postMessage).not.toHaveBeenCalled()
	})

	it('shows an error when the request itself fails', async () => {
		axios.post.mockRejectedValue(new Error('Network Error'))
		OCA.Eurooffice.editorSaveAs(target)
		await flush()

		expect(OCA.Eurooffice.showMessage).toHaveBeenCalledExactlyOnceWith('Can\'t create file', 'error')
	})
})
