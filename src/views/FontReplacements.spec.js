/**
 * SPDX-FileCopyrightText: 2026 Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import FontReplacements from './FontReplacements.vue'

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), put: vi.fn() } }))

const garamond = { font: 'Garamond', replacement: 'EB Garamond', status: 'active' }
const consolas = { font: 'Consolas', replacement: 'Liberation Mono', status: 'pending' }

/**
 * Sets what the document server answers.
 *
 * @param {object} list answer for the font replacements
 */
function serve(list) {
	axios.get.mockImplementation(async (url) => ({
		data: url.endsWith('/families') ? { families: ['EB Garamond', 'Liberation Mono'] } : list,
	}))
}

/** Mounts the section and waits until it has loaded. */
async function mountLoaded() {
	const wrapper = mount(FontReplacements)
	await flushPromises()
	return wrapper
}

const values = (wrapper) => wrapper.findAll('tbody input').map((input) => input.element.value)
const statuses = (wrapper) => wrapper.findAll('.font-replacements__status').map((cell) => cell.text())
const button = (wrapper, text) => wrapper.findAll('button').find((b) => b.text() === text)

describe('FontReplacements', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		serve({ revision: 'r1', needsRegeneration: true, replacements: [garamond, consolas] })
	})

	it('stays hidden when the document server has no font replacements', async () => {
		serve({ available: false })
		expect((await mountLoaded()).text()).toBe('')
	})

	it('shows the list with its status and suggests the installed fonts', async () => {
		const wrapper = await mountLoaded()
		expect(values(wrapper)).toEqual(['Garamond', 'EB Garamond', 'Consolas', 'Liberation Mono'])
		expect(statuses(wrapper)).toEqual(['Active', 'Not applied yet'])
		const list = wrapper.findAll('tbody input')[1].attributes('list')
		expect(wrapper.findAll(`#${list} option`).map((o) => o.attributes('value'))).toEqual(['EB Garamond', 'Liberation Mono'])
	})

	it('saves the whole list with its revision, without empty rows', async () => {
		const wrapper = await mountLoaded()
		expect(button(wrapper, 'Save').attributes('disabled')).toBeDefined()

		await button(wrapper, 'Add replacement').trigger('click')
		await button(wrapper, 'Add replacement').trigger('click')
		await wrapper.findAll('tbody input')[4].setValue(' Georgia ')
		await wrapper.findAll('tbody input')[5].setValue('Gelasio')
		expect(statuses(wrapper)).toEqual(['Active', 'Not applied yet', 'Not saved', ''])

		const georgia = { font: 'Georgia', replacement: 'Gelasio' }
		axios.put.mockResolvedValue({
			data: { revision: 'r2', needsRegeneration: true, replacements: [garamond, consolas, { ...georgia, status: 'replacement-missing' }] },
		})
		await button(wrapper, 'Save').trigger('click')
		await flushPromises()

		expect(axios.put.mock.calls[0][1]).toEqual({
			revision: 'r1',
			replacements: [
				{ font: 'Garamond', replacement: 'EB Garamond' },
				{ font: 'Consolas', replacement: 'Liberation Mono' },
				georgia,
			],
		})
		expect(statuses(wrapper)).toEqual(['Active', 'Not applied yet', 'Replacement not installed'])
		expect(button(wrapper, 'Save').attributes('disabled')).toBeDefined()
	})

	it('does not send a row with only one font', async () => {
		const wrapper = await mountLoaded()
		await wrapper.findAll('tbody input')[1].setValue('')
		await button(wrapper, 'Save').trigger('click')
		expect(axios.put).not.toHaveBeenCalled()
		expect(wrapper.text()).toContain('Enter both the missing font')
	})

	it('keeps the changes after a conflict until the list is loaded again', async () => {
		const wrapper = await mountLoaded()
		await wrapper.findAll('tbody input')[0].setValue('Georgia')
		axios.put.mockRejectedValue({ response: { status: 409, data: { error: 'changed' } } })
		await button(wrapper, 'Save').trigger('click')
		await flushPromises()
		expect(values(wrapper)[0]).toBe('Georgia')

		serve({ revision: 'r2', needsRegeneration: false, replacements: [consolas] })
		await button(wrapper, 'Discard my changes and load the list again').trigger('click')
		await flushPromises()
		expect(values(wrapper)).toEqual(['Consolas', 'Liberation Mono'])
		expect(wrapper.text()).not.toContain('Your changes were not saved')
	})

	it('explains when the document server cannot change the file', async () => {
		const wrapper = await mountLoaded()
		await wrapper.findAll('tbody input')[0].setValue('Georgia')
		axios.put.mockRejectedValue({ response: { status: 500, data: { error: 'x', code: 'not-writable' } } })
		await button(wrapper, 'Save').trigger('click')
		await flushPromises()
		expect(wrapper.text()).toContain('cannot change the file')
	})

	it('shows a running regeneration, then the new status without losing changes', async () => {
		const wrapper = await mountLoaded()
		await button(wrapper, 'Regenerate').trigger('click')
		expect(wrapper.emitted('regenerate')).toHaveLength(1)

		await wrapper.setProps({ regenerating: true })
		expect(statuses(wrapper)).toEqual(['Regenerating…', 'Regenerating…'])
		expect(button(wrapper, 'Regenerate')).toBeUndefined()

		await wrapper.findAll('tbody input')[0].setValue('Georgia')
		serve({ revision: 'r2', needsRegeneration: false, replacements: [garamond, { ...consolas, status: 'active' }] })
		await wrapper.setProps({ regenerating: false })
		await flushPromises()
		expect(values(wrapper)[0]).toBe('Georgia')
		expect(statuses(wrapper)).toEqual(['Not saved', 'Active'])

		// based on the old list, so a change made elsewhere is still noticed
		axios.put.mockRejectedValue({ response: { status: 409 } })
		await button(wrapper, 'Save').trigger('click')
		expect(axios.put.mock.calls[0][1].revision).toBe('r1')
	})
})
