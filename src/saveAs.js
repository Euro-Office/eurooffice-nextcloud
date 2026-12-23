/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { spawnDialog } from '@nextcloud/vue/functions/dialog'
import { defineAsyncComponent } from 'vue'

/**
 * The extension of a file name, with the dot
 *
 * @param {string} name file name
 * @return {string} the extension, or an empty string when there is none
 */
export function getExtension(name) {
	const index = name.lastIndexOf('.')
	return index > 0 ? name.slice(index) : ''
}

/**
 * The file name for what the user typed. The format is chosen in the editor,
 * so the extension always stays the one of that format.
 *
 * @param {string} input what the user typed
 * @param {string} extension extension with the dot
 * @return {string} the file name, or an empty string when only the extension is left
 */
export function toFileName(input, extension) {
	const name = input.trim()
	const stem = extension && name.toLowerCase().endsWith(extension.toLowerCase())
		? name.slice(0, -extension.length).trim()
		: name
	return stem ? stem + extension : ''
}

/**
 * Finds out whether the chosen name is in use, a moment after the last change.
 * There is one lookup for each change, and only the one for the latest change
 * counts, so a late answer never belongs to something else than the user sees.
 *
 * @param {Function} find gives a promise of what has a path, empty when it is free
 * @param {Function} show gets what was found, or null while it is unknown
 * @return {object} the check, see the comments on its functions
 */
export function createNameCheck(find, show) {
	let current = null

	const lookUp = (check) => {
		clearTimeout(check.timer)
		check.answer ??= find(check.path)
			// Only a hint: the server finds a free name when it saves
			.catch(() => null)
			.then((found) => {
				if (check === current) {
					check.shown = true
					show(found)
				}
				return found
			})
		return check.answer
	}

	const stop = () => {
		clearTimeout(current?.timer)
		current = null
		show(null)
	}

	return {
		stop,
		/**
		 * The name or the folder has changed
		 *
		 * @param {string} path the new path
		 */
		start(path) {
			stop()
			const check = { path }
			check.timer = setTimeout(() => lookUp(check), 300)
			current = check
		},
		/**
		 * Whether to save now. Not when the user is only being told now that the
		 * name is in use, or has changed something while waiting for the answer.
		 *
		 * @return {Promise<boolean>} true to save
		 */
		async confirm() {
			const check = current
			if (!check || check.shown) {
				return !!check
			}
			const found = await lookUp(check)
			return !found && check === current
		},
	}
}

/**
 * Ask for the name and the folder of a copy. Shared by the editor page
 * (editor.js) and the page around the editor frame (listener.js).
 *
 * @param {object} saveData what the editor wants to save
 * @param {string} saveData.name suggested file name
 * @param {string} saveData.url address of the file on the document server
 * @param {string} [saveData.dir] folder of the open document
 * @return {Promise<object|null>} saveData with the chosen name and folder, null when cancelled
 */
export async function askSaveTarget(saveData) {
	const target = await spawnDialog(
		defineAsyncComponent(() => import('./views/SaveAsDialog.vue')),
		{ fileName: saveData.name, folder: saveData.dir || '/' },
	)
	return target ? { ...saveData, ...target } : null
}
