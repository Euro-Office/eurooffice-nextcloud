/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { emit } from '@nextcloud/event-bus'
import { announceSavedFile, showSavedFiles } from './savedFile.js'

const stat = vi.hoisted(() => vi.fn())

vi.mock('@nextcloud/event-bus', () => ({ emit: vi.fn() }))
vi.mock('@nextcloud/files/dav', () => ({
	getClient: () => ({ stat }),
	getDefaultPropfind: () => '<propfind/>',
	getRootPath: () => '/files/alice',
	resultToNode: data => ({ node: data }),
}))

describe('a saved copy in the file list', () => {
	beforeAll(() => showSavedFiles())

	const showView = (view) => { window.OCP = { Files: { Router: { params: { view } } } } }

	beforeEach(() => {
		stat.mockReset()
		emit.mockReset()
		showView('files')
	})

	it.each([
		['/Letters', '/files/alice/Letters/letter (2).docx'],
		['/', '/files/alice/letter (2).docx'],
	])('adds a copy in %s', async (dir, path) => {
		stat.mockResolvedValue({ data: 'copy' })
		announceSavedFile({ dir, name: 'letter (2).docx', replaced: false })

		await vi.waitFor(() => expect(emit).toHaveBeenCalledExactlyOnceWith('files:node:created', { node: 'copy' }))
		expect(stat).toHaveBeenCalledExactlyOnceWith(path, { details: true, data: '<propfind/>' })
	})

	it('does not add a copy in the home folder to another view', async () => {
		showView('favorites')
		stat.mockResolvedValueOnce({ data: 'home copy' })
		stat.mockResolvedValue({ data: 'copy' })
		announceSavedFile({ dir: '/', name: 'letter.docx', replaced: false })
		await vi.waitFor(() => expect(stat).toHaveBeenCalledOnce())
		announceSavedFile({ dir: '/Letters', name: 'letter.docx', replaced: false })

		await vi.waitFor(() => expect(emit).toHaveBeenCalledWith('files:node:created', { node: 'copy' }))
		expect(emit).toHaveBeenCalledOnce()
	})

	it('does not add a copy in the home folder when another view is opened meanwhile', async () => {
		stat.mockImplementationOnce(async () => {
			showView('favorites')
			return { data: 'home copy' }
		})
		stat.mockResolvedValue({ data: 'copy' })
		announceSavedFile({ dir: '/', name: 'letter.docx', replaced: false })
		await vi.waitFor(() => expect(stat).toHaveBeenCalledOnce())
		announceSavedFile({ dir: '/Letters', name: 'letter.docx', replaced: false })

		await vi.waitFor(() => expect(emit).toHaveBeenCalledWith('files:node:created', { node: 'copy' }))
		expect(emit).toHaveBeenCalledOnce()
	})

	it('does not fail when the file lists cannot be told', () => {
		const log = vi.spyOn(console, 'error').mockImplementation(() => {})
		vi.stubGlobal('BroadcastChannel', undefined)

		expect(() => announceSavedFile({ dir: '/', name: 'letter.docx', replaced: false })).not.toThrow()
		expect(() => showSavedFiles()).not.toThrow()
		expect(log).toHaveBeenCalledOnce()
		vi.unstubAllGlobals()
		log.mockRestore()
	})

	it('updates a replaced file', async () => {
		stat.mockResolvedValue({ data: 'copy' })
		announceSavedFile({ dir: '/', name: 'letter.docx', replaced: true })

		await vi.waitFor(() => expect(emit).toHaveBeenCalledExactlyOnceWith('files:node:updated', { node: 'copy' }))
	})

	it('leaves the list alone when the copy cannot be read', async () => {
		const log = vi.spyOn(console, 'error').mockImplementation(() => {})
		stat.mockRejectedValue(new Error('404'))
		announceSavedFile({ dir: '/', name: 'letter.docx', replaced: false })

		await vi.waitFor(() => expect(log).toHaveBeenCalledOnce())
		expect(emit).not.toHaveBeenCalled()
		log.mockRestore()
	})
})
