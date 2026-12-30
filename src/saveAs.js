/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { FileType, Permission } from '@nextcloud/files'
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
 * so the extension always stays the one of that format, in upper or lower case.
 *
 * @param {string} input what the user typed
 * @param {string} extension extension with the dot
 * @param {string} [pickedName] name of the file the user picked, which is used as it is
 * @return {string} the file name, or an empty string when only the extension is left
 */
export function toFileName(input, extension, pickedName) {
	if (pickedName && input === pickedName) {
		return pickedName
	}
	const name = input.trim()
	const typed = extension && name.toLowerCase().endsWith(extension.toLowerCase())
		? name.slice(-extension.length)
		: ''
	// A space before the extension stays: "Report .pdf" can be another file than Report.pdf
	const stem = name.slice(0, name.length - typed.length)
	return stem.trim() ? stem + (typed || extension) : ''
}

/**
 * Whether the dialog still shows the file the user picked. Compares what is in
 * the field and not only the file name made from it: " Report.pdf" becomes
 * Report.pdf, but can be the name of another file.
 *
 * @param {object|null} picked name and path of the file the user picked
 * @param {string} input what is in the field
 * @param {string} path the folder and the file name of the copy
 * @return {boolean} true while neither has changed
 */
export function isPicked(picked, input, path) {
	return !!picked && input === picked.name && path === picked.path
}

/**
 * Whether the name of the copy belongs to the open document
 *
 * @param {object|null} node what has the name in the folder
 * @param {string|number} [openFileId] id of the open document
 * @return {boolean} true for the open document
 */
export function isOpenDocument(node, openFileId) {
	return !!node?.id && !!openFileId && node.id === String(openFileId)
}

/**
 * Whether the copy may replace the file that already has its name. Not the open
 * document: its editor session would no longer match the file. So not when the
 * open document is unknown either.
 *
 * @param {object|null} node what has the name in the folder
 * @param {string|number} [openFileId] id of the open document
 * @return {boolean} true when the user can choose to replace it
 */
export function canReplace(node, openFileId) {
	return !!node
		&& node.type === FileType.File
		&& (node.permissions & Permission.UPDATE) !== 0
		&& !!node.id
		&& !!openFileId
		&& !isOpenDocument(node, openFileId)
}

/**
 * Let the user choose a folder, or a file of the same type to take the folder
 * and the name from
 *
 * @param {string} title title of the picker
 * @param {string} folder folder to start in
 * @param {string} extension extension of the copy, with the dot
 * @param {Function} done gets the folder as dir, and the name, id and path when it was a file
 */
export function pickTarget(title, folder, extension, done) {
	const baseName = path => path.slice(path.lastIndexOf('/') + 1)
	// The picker only gives the path, and a folder can be called "a.pdf" too
	const files = new Map()

	OC.dialogs.filepicker(
		title,
		(path) => {
			const name = baseName(path)
			done(files.has(path)
				? { dir: path.slice(0, -name.length - 1) || '/', name, id: files.get(path), path }
				: { dir: path || '/' })
		},
		false,
		undefined,
		true,
		OC.dialogs.FILEPICKER_TYPE_CHOOSE,
		folder,
		{
			allowDirectoryChooser: true,
			filter: ({ id, path, mimetype }) => {
				if (mimetype === 'httpd/unix-directory') {
					return true
				}
				const sameType = getExtension(baseName(path)).toLowerCase() === extension.toLowerCase()
				if (sameType) {
					files.set(path, id)
				}
				return sameType
			},
		},
	)
}

/**
 * Finds out whether the chosen name is in use, a moment after the last change.
 * There is one lookup for each change, and only the one for the latest change
 * counts, so a late answer never belongs to something else than the user sees.
 *
 * @param {Function} find gives a promise of what has a path, empty when it is free
 * @param {Function} show gets what was found, or null while it is unknown, and
 *   whether it is the file the user picked, not another one that has got its name since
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
					show(found, !!check.pickedId && found?.id === String(check.pickedId))
				}
				return found
			})
		return check.answer
	}

	const stop = () => {
		clearTimeout(current?.timer)
		current = null
		show(null, false)
	}

	return {
		stop,
		/**
		 * The name or the folder has changed
		 *
		 * @param {string} path the new path
		 * @param {string|number|null} [pickedId] id of the file the user picked, if any
		 */
		start(path, pickedId = null) {
			stop()
			const check = { path, pickedId }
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
 * @param {string} [saveData.fileId] id of the open document
 * @return {Promise<object|null>} saveData with the chosen name and folder and the id of the
 *   file to replace, null when cancelled
 */
export async function askSaveTarget(saveData) {
	const target = await spawnDialog(
		defineAsyncComponent(() => import('./views/SaveAsDialog.vue')),
		{ fileName: saveData.name, folder: saveData.dir || '/', openFileId: saveData.fileId },
	)
	return target ? { ...saveData, ...target } : null
}
