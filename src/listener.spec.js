/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { emit } from '@nextcloud/event-bus'

const stat = vi.hoisted(() => vi.fn())

vi.mock('@nextcloud/vue/components/NcRichText', () => ({ getLinkWithPicker: vi.fn() }))
vi.mock('@nextcloud/event-bus', async original => ({ ...await original(), emit: vi.fn() }))
vi.mock('@nextcloud/files/dav', () => ({
	getClient: () => ({ stat }),
	getDefaultPropfind: () => '<propfind/>',
	getRootPath: () => '/files/alice',
	resultToNode: data => ({ node: data }),
}))

const selector = '#euroofficeViewerFrame'
const flushObserver = () => new Promise(resolve => setTimeout(resolve))

const addViewerWrapper = (parent = document.body) => {
	const wrapper = document.createElement('div')
	const frame = document.createElement('iframe')
	frame.id = 'euroofficeViewerFrame'
	wrapper.appendChild(frame)
	parent.appendChild(wrapper)
	return wrapper
}

describe('listener frame removal', () => {
	beforeAll(async () => {
		document.head.innerHTML = '<link rel="icon" href="/favicon.ico">'
		document.title = 'Files'
		globalThis.OCA = {}
		await import('./listener.js')
	})

	beforeEach(async () => {
		document.body.innerHTML = ''
		await flushObserver()
		document.title = 'report.docx'
		document.querySelector('link[rel="icon"]').setAttribute('href', '/word.ico')
		OCA.Eurooffice.frameSelector = selector
	})

	it('keeps the frame selector when a prerendered neighbour frame is removed', async () => {
		const previous = addViewerWrapper()
		addViewerWrapper()

		previous.remove()
		await flushObserver()

		expect(OCA.Eurooffice.frameSelector).toBe(selector)
		expect(document.title).toBe('report.docx')
		expect(document.querySelector('link[rel="icon"]').getAttribute('href')).toBe('/word.ico')
	})

	it('resets frame selector, title and favicon when the last frame is removed', async () => {
		const current = addViewerWrapper()

		current.remove()
		await flushObserver()

		expect(OCA.Eurooffice.frameSelector).toBeNull()
		expect(document.title).toBe('Files')
		expect(document.querySelector('link[rel="icon"]').getAttribute('href')).toBe('/favicon.ico')
	})

	it('resets title and favicon when the Viewer closes around the frame', async () => {
		const viewer = document.createElement('div')
		viewer.id = 'viewer'
		document.body.appendChild(viewer)
		addViewerWrapper(viewer)

		viewer.remove()
		await flushObserver()

		expect(OCA.Eurooffice.frameSelector).toBeNull()
		expect(document.title).toBe('Files')
		expect(document.querySelector('link[rel="icon"]').getAttribute('href')).toBe('/favicon.ico')
	})

	it('resets title and favicon when the inline editor closes while the Viewer root stays mounted', async () => {
		const viewer = document.createElement('div')
		viewer.id = 'viewer'
		document.body.appendChild(viewer)
		const container = document.createElement('div')
		container.className = 'eurooffice-iframe-container'
		const frame = document.createElement('iframe')
		frame.id = 'euroofficeFrame'
		container.appendChild(frame)
		document.body.appendChild(container)
		OCA.Eurooffice.frameSelector = '#euroofficeFrame'

		frame.remove()
		await flushObserver()

		expect(OCA.Eurooffice.frameSelector).toBeNull()
		expect(document.title).toBe('Files')
		expect(document.querySelector('link[rel="icon"]').getAttribute('href')).toBe('/favicon.ico')
	})

	it('keeps the title of the open viewer file when a hidden previous office frame is removed', async () => {
		const viewer = document.createElement('div')
		viewer.id = 'viewer'
		document.body.appendChild(viewer)
		const previous = addViewerWrapper(viewer)
		document.title = 'photo.jpg - Nextcloud'

		previous.remove()
		await flushObserver()

		expect(document.title).toBe('photo.jpg - Nextcloud')
		expect(document.querySelector('link[rel="icon"]').getAttribute('href')).toBe('/favicon.ico')
	})
})

describe('onFileSavedAs', () => {
	const saved = (param, source = document.querySelector(selector).contentWindow) => {
		window.dispatchEvent(new MessageEvent('message', { data: { method: 'onFileSavedAs', param }, source }))
		return flushObserver()
	}

	beforeEach(() => {
		document.body.innerHTML = ''
		addViewerWrapper()
		OCA.Eurooffice.frameSelector = selector
		stat.mockReset()
		emit.mockReset()
	})

	it.each([
		['/Letters', '/files/alice/Letters/letter (2).docx'],
		['/', '/files/alice/letter (2).docx'],
	])('adds a copy in %s to the file list', async (dir, path) => {
		stat.mockResolvedValue({ data: 'copy' })
		await saved({ dir, name: 'letter (2).docx' })

		expect(stat).toHaveBeenCalledWith(path, { details: true, data: '<propfind/>' })
		expect(emit).toHaveBeenCalledExactlyOnceWith('files:node:created', { node: 'copy' })
	})

	it('leaves the list alone when the copy cannot be read', async () => {
		const log = vi.spyOn(console, 'error').mockImplementation(() => {})
		stat.mockRejectedValue(new Error('404'))
		await saved({ dir: '/', name: 'letter.docx' })

		expect(emit).not.toHaveBeenCalled()
		expect(log).toHaveBeenCalledOnce()
		log.mockRestore()
	})

	it('ignores messages from other windows', async () => {
		await saved({ dir: '/', name: 'letter.docx' }, window)

		expect(stat).not.toHaveBeenCalled()
	})
})
