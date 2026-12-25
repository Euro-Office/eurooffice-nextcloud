/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { FileType, Permission } from '@nextcloud/files'
import { spawnDialog } from '@nextcloud/vue/functions/dialog'
import { askSaveTarget, canReplace, createNameCheck, getExtension, isOpenDocument, isPicked, pickTarget, toFileName } from './saveAs.js'

vi.mock('@nextcloud/vue/functions/dialog', () => ({ spawnDialog: vi.fn() }))

describe('getExtension', () => {
	it.each([
		['report.docx', '.docx'],
		['report.final.docx', '.docx'],
		['report', ''],
		['.docx', ''],
	])('%s -> "%s"', (name, extension) => {
		expect(getExtension(name)).toBe(extension)
	})
})

describe('isPicked', () => {
	const picked = { name: 'letter.docx', id: '7', path: '/letter.docx' }

	it('is over once the field or the folder changes', () => {
		expect(isPicked(picked, 'letter.docx', '/letter.docx')).toBe(true)
		expect(isPicked(picked, 'letter.docx', '/other/letter.docx')).toBe(false)
		expect(isPicked(null, 'letter.docx', '/letter.docx')).toBe(false)
	})

	// Another file can have this name, and the copy would still be saved as letter.docx
	it.each([' letter.docx', 'letter.docx ', 'letter'])('is over for "%s", which makes the same file name', (input) => {
		expect(toFileName(input, '.docx', picked.name)).toBe(picked.name)
		expect(isPicked(picked, input, picked.path)).toBe(false)
	})
})

describe('toFileName', () => {
	it.each([
		['letter.docx', 'letter.docx'],
		['letter', 'letter.docx'],
		['  letter  ', 'letter.docx'],
		['letter .docx', 'letter .docx'],
		[' letter  .docx ', 'letter  .docx'],
		[' .docx', ''],
		['letter.DOCX', 'letter.DOCX'],
		['letter.pdf', 'letter.pdf.docx'],
		['1. draft', '1. draft.docx'],
		['.docx', ''],
		['   ', ''],
	])('"%s" -> "%s"', (input, name) => {
		expect(toFileName(input, '.docx')).toBe(name)
	})

	it('uses the name of a picked file as it is, until it is changed', () => {
		expect(toFileName('letter .docx', '.docx', 'letter .docx')).toBe('letter .docx')
		expect(toFileName(' letter.docx', '.docx', ' letter.docx')).toBe(' letter.docx')
		expect(toFileName('letter ', '.docx', ' letter.docx')).toBe('letter.docx')
	})

	it('leaves a name alone when the format has no extension', () => {
		expect(toFileName(' letter ', '')).toBe('letter')
	})
})

describe('canReplace', () => {
	const file = { type: FileType.File, permissions: Permission.READ | Permission.UPDATE, id: '7' }

	it.each([
		['another file', file, '42', true],
		['a file when the open document is unknown', file, '', false],
		['the open document', file, '7', false],
		['a file without an id', { ...file, id: undefined }, '42', false],
		['a file the user cannot change', { ...file, permissions: Permission.READ }, '42', false],
		['a folder', { ...file, type: FileType.Folder }, '42', false],
		['a free name', null, '42', false],
	])('%s', (what, node, openFileId, expected) => {
		expect(canReplace(node, openFileId)).toBe(expected)
	})
})

describe('isOpenDocument', () => {
	it.each([
		['the open document', { id: '7' }, 7, true],
		['another file', { id: '7' }, '42', false],
		['a file when the open document is unknown', { id: '7' }, undefined, false],
		['a file without an id', { id: undefined }, 'undefined', false],
		['a free name', null, '42', false],
	])('%s', (what, node, openFileId, expected) => {
		expect(isOpenDocument(node, openFileId)).toBe(expected)
	})
})

describe('pickTarget', () => {
	const nodes = [
		{ path: '/Work/Sub', mimetype: 'httpd/unix-directory' },
		{ path: '/Work/Old.pdf', mimetype: 'httpd/unix-directory' },
		{ id: 7, path: '/Work/Report.pdf', mimetype: 'application/pdf' },
		{ id: 8, path: '/Work/Scan.PDF', mimetype: 'application/pdf' },
		{ path: '/Work/Report.docx', mimetype: 'application/octet-stream' },
		{ id: 9, path: '/Top.pdf', mimetype: 'application/pdf' },
	]
	let listed

	// The picker lists what the filter lets through, and gives the path of what is chosen
	const pick = (path) => {
		const done = vi.fn()
		globalThis.OC = {
			dialogs: {
				FILEPICKER_TYPE_CHOOSE: 1,
				filepicker: vi.fn((title, callback, multiple, mimes, modal, type, folder, options) => {
					listed = nodes.filter(options.filter).map(node => node.path)
					callback(path)
				}),
			},
		}
		pickTarget('Choose', '/Work', '.pdf', done)
		return done.mock.calls[0][0]
	}

	it('lists folders and files of the same type', () => {
		pick('/Work')
		expect(listed).toEqual(['/Work/Sub', '/Work/Old.pdf', '/Work/Report.pdf', '/Work/Scan.PDF', '/Top.pdf'])
		expect(OC.dialogs.filepicker.mock.calls[0][6]).toBe('/Work')
	})

	it.each([
		['a file', '/Work/Report.pdf', { dir: '/Work', name: 'Report.pdf', id: 7, path: '/Work/Report.pdf' }],
		['a file with its extension in upper case', '/Work/Scan.PDF', { dir: '/Work', name: 'Scan.PDF', id: 8, path: '/Work/Scan.PDF' }],
		['a file in the home folder', '/Top.pdf', { dir: '/', name: 'Top.pdf', id: 9, path: '/Top.pdf' }],
		['a folder', '/Work/Sub', { dir: '/Work/Sub' }],
		['a folder that looks like a file', '/Work/Old.pdf', { dir: '/Work/Old.pdf' }],
		['the home folder', '/', { dir: '/' }],
	])('gives the folder and the name of %s', (what, path, target) => {
		expect(pick(path)).toEqual(target)
	})
})

describe('createNameCheck', () => {
	let answers, find, show, check
	const settle = () => vi.advanceTimersByTimeAsync(0)

	beforeEach(() => {
		vi.useFakeTimers()
		answers = []
		find = vi.fn(() => new Promise((resolve, reject) => answers.push({ resolve, reject })))
		show = vi.fn()
		check = createNameCheck(find, show)
	})

	afterEach(() => vi.useRealTimers())

	it('looks a name up when the typing has stopped', async () => {
		check.start('/a')
		check.start('/ab')
		await vi.advanceTimersByTimeAsync(300)
		answers[0].resolve('file')
		await settle()

		expect(find).toHaveBeenCalledExactlyOnceWith('/ab')
		expect(show).toHaveBeenLastCalledWith('file', false)
		expect(await check.confirm()).toBe(true)
	})

	it('shows a name in use before it is saved, also right after typing', async () => {
		check.start('/a')
		const saved = check.confirm()
		answers[0].resolve('file')

		expect(await saved).toBe(false)
		expect(show).toHaveBeenLastCalledWith('file', false)
		expect(await check.confirm()).toBe(true)
	})

	it.each([
		['is free', answer => answer.resolve(null)],
		['cannot be looked up', answer => answer.reject(new Error('503'))],
	])('saves at once when the name %s', async (what, reply) => {
		check.start('/a')
		const saved = check.confirm()
		reply(answers[0])

		expect(await saved).toBe(true)
	})

	it('does not save when the folder is changed while it waits', async () => {
		check.start('/private/a')
		const saved = check.confirm()
		check.start('/shared/a')
		await vi.advanceTimersByTimeAsync(300)
		answers[1].resolve(null)
		await settle()
		answers[0].resolve(null)

		expect(await saved).toBe(false)
	})

	it('ignores an answer from before the latest change, also for the same name', async () => {
		check.start('/a')
		await vi.advanceTimersByTimeAsync(300)
		check.start('/b')
		check.start('/a')
		await vi.advanceTimersByTimeAsync(300)
		answers[1].resolve('new file')
		await settle()
		answers[0].resolve('old file')
		await settle()

		expect(show).toHaveBeenLastCalledWith('new file', false)
	})

	it('tells that the user picked the file, until the name changes', async () => {
		check.start('/a', 7)
		await vi.advanceTimersByTimeAsync(300)
		answers[0].resolve({ id: '7' })
		await settle()
		expect(show).toHaveBeenLastCalledWith({ id: '7' }, true)

		check.start('/ab')
		expect(show).toHaveBeenLastCalledWith(null, false)
		await vi.advanceTimersByTimeAsync(300)
		answers[1].resolve('other file')
		await settle()
		expect(show).toHaveBeenLastCalledWith('other file', false)
	})

	it.each([
		['another file has got the name of the picked file', 7, { id: '8' }],
		['the id of the picked file is unknown', null, { id: undefined }],
		['the picked file is gone', 7, null],
	])('does not tell that the user picked the file when %s', async (what, pickedId, found) => {
		check.start('/a', pickedId)
		await vi.advanceTimersByTimeAsync(300)
		answers[0].resolve(found)
		await settle()

		expect(show).toHaveBeenLastCalledWith(found, false)
	})

	it('waits for the running lookup instead of asking again', async () => {
		check.start('/a')
		await vi.advanceTimersByTimeAsync(300)
		const saved = check.confirm()
		answers[0].resolve('file')

		expect(await saved).toBe(false)
		expect(find).toHaveBeenCalledOnce()
	})

	it('does not save when the name is not valid', async () => {
		check.start('/a')
		check.stop()
		await vi.advanceTimersByTimeAsync(300)

		expect(find).not.toHaveBeenCalled()
		expect(await check.confirm()).toBe(false)
	})
})

describe('askSaveTarget', () => {
	const saveData = { name: 'report.docx', url: 'https://office.example.com/file', dir: '/Letters', fileId: '42' }

	beforeEach(() => spawnDialog.mockReset())

	it('returns the chosen name and folder with the address of the file', async () => {
		spawnDialog.mockResolvedValue({ name: 'letter.docx', dir: '/', replaceId: '7' })

		expect(await askSaveTarget(saveData)).toEqual({ ...saveData, name: 'letter.docx', dir: '/', replaceId: '7' })
		expect(spawnDialog.mock.calls[0][1]).toEqual({ fileName: 'report.docx', folder: '/Letters', openFileId: '42' })
	})

	it('returns null when the dialog is cancelled or closed', async () => {
		spawnDialog.mockResolvedValue(null)

		expect(await askSaveTarget(saveData)).toBeNull()
	})

	it('starts in the home folder when the folder of the document is unknown', async () => {
		spawnDialog.mockResolvedValue(null)
		await askSaveTarget({ name: 'report.docx', url: saveData.url })

		expect(spawnDialog.mock.calls[0][1].folder).toBe('/')
	})
})
