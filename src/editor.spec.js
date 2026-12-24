/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import axios from '@nextcloud/axios'

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => '/index.php' + url }))
vi.mock('@nextcloud/moment', () => ({ default: vi.fn() }))
vi.mock('./smartpicker.js', () => ({ describeRegistry: vi.fn(), handleSmartPickerRequest: vi.fn(), hasProviderRegistry: vi.fn(), listProviders: vi.fn() }))
vi.mock('./userActivity.js', () => ({ createUserActivityHandler: vi.fn() }))

const renameUrl = '/index.php/apps/eurooffice/ajax/rename'
const pathUrl = '/index.php/apps/eurooffice/ajax/path'
const reload = 'Reload the page to see the current name.'

const settle = () => new Promise(resolve => setTimeout(resolve))

/**
 * A promise for an axios request that the test answers later
 */
const deferred = () => {
	let answer
	const promise = new Promise((resolve) => {
		answer = resolve
	})
	return { promise, resolve: (data) => answer({ data }) }
}

/**
 * A failed axios request
 *
 * @param {number} status HTTP status
 * @param {object} data response body
 */
const failure = (status, data = {}) => Promise.reject(Object.assign(new Error('Request failed with status code ' + status), { response: { status, data } }))

describe('rename from the editor title', () => {
	beforeAll(async () => {
		globalThis.OCA = {}
		globalThis.t = (app, text) => text
		await import('./editor.js')
	})

	beforeEach(() => {
		vi.resetAllMocks()
		window.history.replaceState(null, '', '/index.php/apps/eurooffice/42?filePath=%2FDocs%2FReport.docx')
		Object.assign(OCA.Eurooffice, {
			fileId: '42',
			filePath: '/Docs/Report.docx',
			shareToken: undefined,
			inframe: false,
			documentTitle: 'Report.docx',
			setDocumentTitle: vi.fn((title) => {
				OCA.Eurooffice.documentTitle = title
			}),
			showMessage: vi.fn(),
		})
	})

	afterEach(async () => {
		// Lets every request finish, so none is still pending in the next test
		await settle()
	})

	describe('onRequestRename', () => {
		it('sends the typed name and takes the name and path of the answer', async () => {
			axios.post.mockResolvedValue({ data: { name: 'Plan.docx', path: '/Docs/Plan.docx', titleSent: true } })

			OCA.Eurooffice.onRequestRename({ data: 'Plan' })
			await settle()

			expect(axios.post).toHaveBeenCalledWith(renameUrl, { fileId: '42', filePath: '/Docs/Report.docx', name: 'Plan' })
			expect(OCA.Eurooffice.documentTitle).toBe('Plan.docx')
			expect(OCA.Eurooffice.filePath).toBe('/Docs/Plan.docx')
			expect(new URL(window.location.href).searchParams.get('filePath')).toBe('/Docs/Plan.docx')
			expect(OCA.Eurooffice.showMessage).not.toHaveBeenCalled()
		})

		it('tells the Files page in the frame around the editor', async () => {
			OCA.Eurooffice.inframe = true
			const postMessage = vi.spyOn(window.parent, 'postMessage').mockImplementation(() => {})
			axios.post.mockResolvedValue({ data: { name: 'Plan.docx', path: '/Docs/Plan.docx', titleSent: true } })

			OCA.Eurooffice.onRequestRename({ data: 'Plan' })
			await settle()

			expect(postMessage).toHaveBeenCalledWith({
				method: 'editorRenamed',
				param: { oldPath: '/Docs/Report.docx', path: '/Docs/Plan.docx' },
			}, '*')
			postMessage.mockRestore()
		})

		it('asks for a reload when the title was not sent to the editors', async () => {
			axios.post.mockResolvedValue({
				data: {
					name: 'Plan (2).docx',
					path: '/Docs/Plan (2).docx',
					titleSent: false,
					message: 'A file with this name already exists. The file was renamed to "Plan (2).docx".',
				},
			})

			OCA.Eurooffice.onRequestRename({ data: 'Plan' })
			await settle()

			expect(OCA.Eurooffice.showMessage).toHaveBeenCalledWith('A file with this name already exists. The file was renamed to "Plan (2).docx". ' + reload)
		})

		it('shows the error alone when the server sent the current name back', async () => {
			axios.post.mockReturnValue(failure(423, { error: 'The file is locked and cannot be renamed', name: 'Report.docx', titleSent: true }))

			OCA.Eurooffice.onRequestRename({ data: 'Plan' })
			await settle()

			expect(OCA.Eurooffice.showMessage).toHaveBeenCalledWith('The file is locked and cannot be renamed', 'error')
			expect(OCA.Eurooffice.filePath).toBe('/Docs/Report.docx')
		})

		it('asks for a reload when the server sent nothing, as for a user who may not rename', async () => {
			axios.post.mockReturnValue(failure(403, { error: 'You do not have permission to rename this file' }))

			OCA.Eurooffice.onRequestRename({ data: 'Plan' })
			await settle()

			expect(OCA.Eurooffice.showMessage).toHaveBeenCalledWith('You do not have permission to rename this file. ' + reload, 'error')
		})

		it.each([
			[429, 'Too many renames in a short time. Wait a minute, then reload the page and try again.'],
			[412, 'Your session has expired. Reload the page and try again.'],
			[401, 'Your session has expired. Reload the page and try again.'],
		])('explains a %i', async (status, message) => {
			axios.post.mockReturnValue(failure(status, { message: 'CSRF check failed' }))

			OCA.Eurooffice.onRequestRename({ data: 'Plan' })
			await settle()

			expect(OCA.Eurooffice.showMessage).toHaveBeenCalledWith(message, 'error')
		})

		it('takes the name and path from the answer to the latest rename', async () => {
			const first = deferred()
			const second = deferred()
			axios.post.mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise)

			OCA.Eurooffice.onRequestRename({ data: 'Plan' })
			OCA.Eurooffice.onRequestRename({ data: 'Budget' })
			second.resolve({ name: 'Budget.docx', path: '/Docs/Budget.docx', titleSent: true })
			await settle()
			first.resolve({ name: 'Plan.docx', path: '/Docs/Plan.docx', titleSent: true })
			await settle()

			expect(OCA.Eurooffice.documentTitle).toBe('Budget.docx')
			expect(OCA.Eurooffice.filePath).toBe('/Docs/Budget.docx')
		})
	})

	describe('onMetaChange', () => {
		it('shows a co-editor\'s title and asks for the path, not for the editor config', async () => {
			axios.get.mockResolvedValue({ data: { name: 'Plan.docx', path: '/Docs/Plan.docx' } })

			OCA.Eurooffice.onMetaChange({ data: { title: 'Plan.docx' } })
			await settle()

			expect(OCA.Eurooffice.setDocumentTitle).toHaveBeenCalledWith('Plan.docx')
			expect(axios.get).toHaveBeenCalledTimes(1)
			expect(axios.get).toHaveBeenCalledWith(pathUrl, { params: { fileId: '42', filePath: '/Docs/Report.docx' } })
			expect(OCA.Eurooffice.filePath).toBe('/Docs/Plan.docx')
		})

		it('does nothing for the title the editor has', async () => {
			OCA.Eurooffice.onMetaChange({ data: { title: 'Report.docx' } })
			await settle()

			expect(OCA.Eurooffice.setDocumentTitle).not.toHaveBeenCalled()
			expect(axios.get).not.toHaveBeenCalled()
		})

		it('asks for no path during the user\'s own rename, whose answer has it', async () => {
			const rename = deferred()
			axios.post.mockReturnValue(rename.promise)

			OCA.Eurooffice.onRequestRename({ data: 'Plan' })
			OCA.Eurooffice.onMetaChange({ data: { title: 'Plan.docx' } })
			rename.resolve({ name: 'Plan.docx', path: '/Docs/Plan.docx', titleSent: true })
			await settle()

			expect(axios.get).not.toHaveBeenCalled()
			expect(OCA.Eurooffice.filePath).toBe('/Docs/Plan.docx')
		})

		it('takes a co-editor\'s later title and its path after the user\'s own rename', async () => {
			const rename = deferred()
			axios.post.mockReturnValue(rename.promise)
			axios.get.mockResolvedValue({ data: { name: 'Budget.docx', path: '/Docs/Budget.docx' } })

			OCA.Eurooffice.onRequestRename({ data: 'Plan' })
			OCA.Eurooffice.onMetaChange({ data: { title: 'Plan.docx' } })
			OCA.Eurooffice.onMetaChange({ data: { title: 'Budget.docx' } })
			rename.resolve({ name: 'Plan.docx', path: '/Docs/Plan.docx', titleSent: true })
			await settle()

			expect(OCA.Eurooffice.documentTitle).toBe('Budget.docx')
			expect(axios.get).toHaveBeenCalledTimes(1)
			expect(axios.get).toHaveBeenCalledWith(pathUrl, { params: { fileId: '42', filePath: '/Docs/Plan.docx' } })
			expect(OCA.Eurooffice.filePath).toBe('/Docs/Budget.docx')
		})

		it('keeps the user\'s new name when its title was not sent, after a co-editor\'s title', async () => {
			const rename = deferred()
			axios.post.mockReturnValue(rename.promise)

			OCA.Eurooffice.onRequestRename({ data: 'Plan' })
			OCA.Eurooffice.onMetaChange({ data: { title: 'Budget.docx' } })
			rename.resolve({ name: 'Plan.docx', path: '/Docs/Plan.docx', titleSent: false })
			await settle()

			expect(OCA.Eurooffice.documentTitle).toBe('Plan.docx')
			expect(axios.get).not.toHaveBeenCalled()
			expect(OCA.Eurooffice.filePath).toBe('/Docs/Plan.docx')
			expect(OCA.Eurooffice.showMessage).toHaveBeenCalledWith(reload)
		})

		it('asks for the path of a co-editor\'s rename after the user\'s own rename failed', async () => {
			axios.post.mockReturnValue(failure(423, { error: 'The file is locked and cannot be renamed', name: 'Budget.docx', titleSent: true }))
			axios.get.mockResolvedValue({ data: { name: 'Budget.docx', path: '/Docs/Budget.docx' } })

			OCA.Eurooffice.onRequestRename({ data: 'Plan' })
			OCA.Eurooffice.onMetaChange({ data: { title: 'Budget.docx' } })
			await settle()

			expect(OCA.Eurooffice.documentTitle).toBe('Budget.docx')
			expect(axios.get).toHaveBeenCalledTimes(1)
			expect(OCA.Eurooffice.filePath).toBe('/Docs/Budget.docx')
		})

		it('asks for no path on a share link', async () => {
			OCA.Eurooffice.shareToken = 'link'

			OCA.Eurooffice.onMetaChange({ data: { title: 'Plan.docx' } })
			await settle()

			expect(OCA.Eurooffice.setDocumentTitle).toHaveBeenCalledWith('Plan.docx')
			expect(axios.get).not.toHaveBeenCalled()
		})

		it('keeps the path of the latest answer when answers arrive out of order', async () => {
			const first = deferred()
			const second = deferred()
			axios.get.mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise)

			OCA.Eurooffice.onMetaChange({ data: { title: 'Plan.docx' } })
			OCA.Eurooffice.onMetaChange({ data: { title: 'Budget.docx' } })
			second.resolve({ name: 'Budget.docx', path: '/Docs/Budget.docx' })
			await settle()
			first.resolve({ name: 'Plan.docx', path: '/Docs/Plan.docx' })
			await settle()

			expect(OCA.Eurooffice.filePath).toBe('/Docs/Budget.docx')
		})

		it('does not let an older path answer undo the user\'s own rename', async () => {
			const path = deferred()
			axios.get.mockReturnValue(path.promise)
			axios.post.mockResolvedValue({ data: { name: 'Budget.docx', path: '/Docs/Budget.docx', titleSent: true } })

			OCA.Eurooffice.onMetaChange({ data: { title: 'Plan.docx' } })
			OCA.Eurooffice.onRequestRename({ data: 'Budget' })
			await settle()
			path.resolve({ name: 'Plan.docx', path: '/Docs/Plan.docx' })
			await settle()

			expect(OCA.Eurooffice.filePath).toBe('/Docs/Budget.docx')
		})

		it('keeps the path when the server cannot give it', async () => {
			const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
			axios.get.mockReturnValue(failure(409, { error: 'The file has been moved or renamed since it was opened' }))

			OCA.Eurooffice.onMetaChange({ data: { title: 'Plan.docx' } })
			await settle()

			expect(OCA.Eurooffice.filePath).toBe('/Docs/Report.docx')
			expect(warn).toHaveBeenCalled()
			warn.mockRestore()
		})
	})

	describe('editor events', () => {
		/**
		 * Load the editor on a page and return the events it gives the Document Server
		 *
		 * @param {object} dataset data attributes of the editor element
		 * @param {string|null} uid the logged-in user
		 */
		const loadEditor = async (dataset, uid) => {
			document.body.innerHTML = '<div id="iframeEditor"></div>'
			Object.assign(document.getElementById('iframeEditor').dataset, dataset)
			globalThis.OC = {
				getCurrentUser: () => ({ uid }),
				linkToOCS: (path) => '/ocs/v2.php/' + path + '/',
				filePath: () => '/word.ico',
				requestToken: 'token',
				theme: { title: 'Nextcloud' },
			}
			globalThis.DocsAPI = { DocEditor: Object.assign(vi.fn(), { version: () => '9.0.0' }) }
			axios.get.mockResolvedValue({ data: { documentServerUrl: 'https://ds.example/', document: { key: 'key', title: 'Report.docx' }, documentType: 'word', _canRename: true, _file_path: '/Docs/Report.docx' } })

			OCA.Eurooffice.InitEditor()
			await settle()
			Array.from(document.head.querySelectorAll('script')).pop().onload()

			return globalThis.DocsAPI.DocEditor.mock.calls[0][1].events
		}

		it('makes the title editable for a logged-in user', async () => {
			const events = await loadEditor({ id: '42', path: '/Docs/Report.docx' }, 'alice')

			expect(events.onRequestRename).toBe(OCA.Eurooffice.onRequestRename)
			expect(events.onMetaChange).toBe(OCA.Eurooffice.onMetaChange)
		})

		it('shows a co-editor\'s title on a share link without a login', async () => {
			const events = await loadEditor({ sharetoken: 'link' }, null)

			expect(events.onRequestRename).toBeUndefined()
			expect(events.onMetaChange).toBe(OCA.Eurooffice.onMetaChange)
		})
	})
})
