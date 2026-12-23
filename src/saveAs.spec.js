/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { spawnDialog } from '@nextcloud/vue/functions/dialog'
import { askSaveTarget, createNameCheck, getExtension, toFileName } from './saveAs.js'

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

describe('toFileName', () => {
	it.each([
		['letter.docx', 'letter.docx'],
		['letter', 'letter.docx'],
		['  letter  ', 'letter.docx'],
		['letter .docx', 'letter.docx'],
		['letter.DOCX', 'letter.docx'],
		['letter.pdf', 'letter.pdf.docx'],
		['1. draft', '1. draft.docx'],
		['.docx', ''],
		['   ', ''],
	])('"%s" -> "%s"', (input, name) => {
		expect(toFileName(input, '.docx')).toBe(name)
	})

	it('leaves a name alone when the format has no extension', () => {
		expect(toFileName(' letter ', '')).toBe('letter')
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
		expect(show).toHaveBeenLastCalledWith('file')
		expect(await check.confirm()).toBe(true)
	})

	it('shows a name in use before it is saved, also right after typing', async () => {
		check.start('/a')
		const saved = check.confirm()
		answers[0].resolve('file')

		expect(await saved).toBe(false)
		expect(show).toHaveBeenLastCalledWith('file')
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

		expect(show).toHaveBeenLastCalledWith('new file')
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
	const saveData = { name: 'report.docx', url: 'https://office.example.com/file', dir: '/Letters' }

	beforeEach(() => spawnDialog.mockReset())

	it('returns the chosen name and folder with the address of the file', async () => {
		spawnDialog.mockResolvedValue({ name: 'letter.docx', dir: '/' })

		expect(await askSaveTarget(saveData)).toEqual({ name: 'letter.docx', url: saveData.url, dir: '/' })
		expect(spawnDialog.mock.calls[0][1]).toEqual({ fileName: 'report.docx', folder: '/Letters' })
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
