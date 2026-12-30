/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { emit } from '@nextcloud/event-bus'
import { getClient, getDefaultPropfind, getRootPath, resultToNode } from '@nextcloud/files/dav'

const CHANNEL = 'eurooffice-saved-file'

/**
 * Tell the open Files pages that a copy was saved. The editor runs in a frame
 * on the Files page or in a tab of its own, so this goes to all of them.
 *
 * @param {object} saved the saved copy
 * @param {string} saved.dir its folder
 * @param {string} saved.name its file name
 * @param {boolean} saved.replaced whether it replaced a file
 */
export function announceSavedFile(saved) {
	try {
		const channel = new BroadcastChannel(CHANNEL)
		channel.postMessage(saved)
		channel.close()
	} catch (error) {
		// The copy is saved, only the lists are not up to date
		console.error('Could not tell the file lists about the copy', error)
	}
}

/**
 * Show the copies that are saved from now on in the file list of this page
 */
export function showSavedFiles() {
	if (!window.BroadcastChannel) {
		return
	}
	new BroadcastChannel(CHANNEL).addEventListener('message', async ({ data: { dir, name, replaced } }) => {
		const folder = dir.replace(/\/+$/, '')
		try {
			const path = getRootPath() + folder + '/' + name
			const result = await getClient().stat(path, { details: true, data: getDefaultPropfind() })
			// The Files app adds a new file in the top folder to any view that is open, also to Favorites.
			// Checked last, because another view may have been opened meanwhile.
			if (!replaced && !folder && window.OCP?.Files?.Router?.params?.view !== 'files') {
				return
			}
			emit(replaced ? 'files:node:updated' : 'files:node:created', resultToNode(result.data))
		} catch (error) {
			// The copy is saved, only the list is not up to date
			console.error('Could not update the file list', error)
		}
	})
}
