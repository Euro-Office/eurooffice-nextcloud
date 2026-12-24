/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { emit } from '@nextcloud/event-bus'
import { getClient } from '@nextcloud/files/dav'

const remoteURL = 'https://cloud.example/remote.php/dav'

vi.mock('@nextcloud/files', () => ({ File: class {}, registerFileAction: vi.fn(), Permission: {}, DefaultType: {}, addNewFileMenuEntry: vi.fn(), getSidebar: vi.fn() }))
vi.mock('@nextcloud/files/dav', () => ({
	getClient: vi.fn(),
	getRemoteURL: () => remoteURL,
	getRootPath: () => '/files/alice',
	getDefaultPropfind: () => '',
	resultToNode: (stat) => ({ source: remoteURL + stat.filename }),
}))
vi.mock('@nextcloud/event-bus', () => ({ emit: vi.fn() }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => '/index.php' + url }))
vi.mock('@nextcloud/auth', () => ({ getCurrentUser: () => ({ uid: 'alice' }) }))
vi.mock('@nextcloud/vue/functions/dialog', () => ({ spawnDialog: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }))
vi.mock('@nextcloud/sharing/public', () => ({ isPublicShare: () => false, getSharingToken: () => null }))
vi.mock('@nextcloud/initial-state', () => ({ loadState: vi.fn() }))

const settle = () => new Promise(resolve => setTimeout(resolve))

describe('rename in the editor, seen from the Files app', () => {
	beforeAll(async () => {
		globalThis.OCA = {}
		globalThis.OCP = { InitialState: { loadState: () => ({ formats: {} }) } }
		globalThis.t = (app, text) => text
		globalThis._oc_appswebroots = {}
		await import('./main.js')
	})

	/**
	 * Report a rename from the editor, and the path in the user's folder that Files then finds
	 *
	 * @param {string} oldPath path before the rename
	 * @param {string} path path after the rename
	 */
	const rename = async (oldPath, path) => {
		getClient.mockReturnValue({ stat: vi.fn().mockResolvedValue({ data: { filename: '/files/alice' + path } }) })
		OCA.Eurooffice.onEditorRenamed({ oldPath, path })
		await settle()
	}

	beforeEach(() => {
		vi.clearAllMocks()
		OCA.Eurooffice.context = { fileName: 'Report.docx', dir: '/Docs' }
	})

	it('tells Files about the new name in the same folder', async () => {
		await rename('/Docs/Report.docx', '/Docs/Plan.docx')

		expect(OCA.Eurooffice.context).toEqual({ fileName: 'Plan.docx', dir: '/Docs' })
		expect(emit).toHaveBeenCalledWith('files:node:moved', {
			node: { source: remoteURL + '/files/alice/Docs/Plan.docx' },
			oldSource: remoteURL + '/files/alice/Docs/Report.docx',
		})
	})

	it('takes the folder from the path when someone moved the file', async () => {
		await rename('/Docs/Report.docx', '/Archive/Plan.docx')

		expect(OCA.Eurooffice.context).toEqual({ fileName: 'Plan.docx', dir: '/Archive' })
	})

	it('tells Files the old path when someone moved the file', async () => {
		await rename('/Docs/Report.docx', '/Archive/Plan.docx')

		expect(emit).toHaveBeenCalledWith('files:node:moved', {
			node: { source: remoteURL + '/files/alice/Archive/Plan.docx' },
			oldSource: remoteURL + '/files/alice/Docs/Report.docx',
		})
	})

	it('keeps "/" as the folder of a file in the root folder', async () => {
		await rename('/Docs/Report.docx', '/Plan.docx')

		expect(OCA.Eurooffice.context).toEqual({ fileName: 'Plan.docx', dir: '/' })
	})

	it('leaves the context of another file alone', async () => {
		OCA.Eurooffice.context = { fileName: 'Other.docx', dir: '/Docs' }

		await rename('/Docs/Report.docx', '/Archive/Plan.docx')

		expect(OCA.Eurooffice.context).toEqual({ fileName: 'Other.docx', dir: '/Docs' })
	})
})
