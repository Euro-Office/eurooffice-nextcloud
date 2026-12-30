/**
 * SPDX-FileCopyrightText: 2026 Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import NcSelect from '@nextcloud/vue/components/NcSelect'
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

const selects = (wrapper) => wrapper.findAllComponents(NcSelect)
const names = (wrapper) => wrapper.findAll('tbody tr td:first-child input')
const values = (wrapper) => names(wrapper).flatMap((input, i) => [input.element.value, selects(wrapper)[i].props('modelValue')])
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
		// all of them, also when a font is chosen already
		const options = () => selects(wrapper)[0].props('options')
		expect(options()).toEqual(['EB Garamond', 'Liberation Mono'])
		await selects(wrapper)[0].vm.$emit('search', 'liberation mono')
		expect(options()).toEqual(['EB Garamond', 'Liberation Mono'])
		await selects(wrapper)[0].vm.$emit('search', 'Just uploaded')
		expect(options()).toEqual(['EB Garamond', 'Liberation Mono', 'Just uploaded'])
		const isMatch = selects(wrapper)[0].props('filterBy')
		expect(['LIBERATION', 'liberation-m', 'ebgar', 'arial'].map((text) => options().filter((family) => isMatch(family, family, text))[0]))
			.toEqual(['Liberation Mono', 'Liberation Mono', 'EB Garamond', undefined])
	})

	it('saves the whole list with its revision, without empty rows', async () => {
		const wrapper = await mountLoaded()
		expect(button(wrapper, 'Save').attributes('disabled')).toBeDefined()

		await button(wrapper, 'Add replacement').trigger('click')
		await button(wrapper, 'Add replacement').trigger('click')
		await names(wrapper)[2].setValue(' Georgia ')
		await selects(wrapper)[2].vm.$emit('update:modelValue', 'Gelasio')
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

	it('keeps the rows in their place while they are changed', async () => {
		serve({ revision: 'r1', needsRegeneration: true, replacements: [garamond, consolas] })
		const wrapper = await mountLoaded()
		await button(wrapper, 'Add replacement').trigger('click')
		await names(wrapper)[0].setValue('Georgia')
		expect(names(wrapper).map((input) => input.element.value)).toEqual(['Georgia', 'Consolas', ''])
		await wrapper.findAll('tbody tr')[0].find('td:last-child button').trigger('click')
		expect(names(wrapper).map((input) => input.element.value)).toEqual(['Consolas', ''])
	})

	it('takes names for the same font like the document server does', async () => {
		serve({ revision: 'r1', needsRegeneration: true, replacements: [garamond] })
		const wrapper = await mountLoaded()
		wrapper.vm.families = ['Ærø Sans']
		const options = () => selects(wrapper)[0].props('options')
		expect(wrapper.vm.isMatch('Ærø Sans', 'Ærø Sans', 'ærø-sans')).toBe(true)
		await selects(wrapper)[0].vm.$emit('search', 'ÆRØ-SANS')
		expect(options()).toEqual(['Ærø Sans'])
		// an accent makes it another font, and so does the case of other scripts
		await selects(wrapper)[0].vm.$emit('search', 'Érø Sans')
		expect(options()).toEqual(['Ærø Sans', 'Érø Sans'])
		wrapper.vm.families = ['Ж']
		expect(wrapper.vm.isMatch('Ж', 'Ж', 'ж')).toBe(true)
		await selects(wrapper)[0].vm.$emit('search', 'ж')
		expect(options()).toEqual(['Ж', 'ж'])
	})

	it('does not send a row with only one font', async () => {
		const wrapper = await mountLoaded()
		await names(wrapper)[0].setValue('')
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

	/** Mounts the section with a changed row that was refused, and holds back the answers from then on. */
	async function mountWithConflict() {
		const wrapper = await mountLoaded()
		await names(wrapper)[0].setValue('Georgia')
		axios.put.mockRejectedValue({ response: { status: 409, data: { error: 'changed' } } })
		await button(wrapper, 'Save').trigger('click')
		await flushPromises()
		const answers = []
		axios.get.mockImplementation((url) => url.endsWith('/families')
			? Promise.resolve({ data: { families: [] } })
			: new Promise((resolve, reject) => answers.push({ resolve, reject })))
		return { wrapper, answers, discard: () => button(wrapper, 'Discard my changes and load the list again').trigger('click') }
	}
	const list = (revision, ...replacements) => ({ data: { revision, needsRegeneration: false, replacements } })

	it('is locked while the list is loaded again after a conflict', async () => {
		const { wrapper, answers, discard } = await mountWithConflict()
		const isLocked = () => [
			...names(wrapper).map(({ element }) => element.disabled),
			...selects(wrapper).map((select) => select.props('disabled')),
			button(wrapper, 'Add replacement').element.disabled,
		]
		await discard()
		expect(new Set(isLocked())).toEqual(new Set([true]))
		answers[0].reject(new Error('timeout'))
		await flushPromises()
		// the rows are still there when the list could not be loaded
		expect(new Set(isLocked())).toEqual(new Set([false]))
		expect(values(wrapper)[0]).toBe('Georgia')
		expect(wrapper.text()).toContain('Failed to load the font replacements')

		// and the list can be asked for once more
		await discard()
		answers[1].resolve(list('r2', consolas))
		await flushPromises()
		expect(values(wrapper)).toEqual(['Consolas', 'Liberation Mono'])
		expect(wrapper.find('.font-replacements__note').exists()).toBe(false)
	})

	it('forgets that the list could not be loaded once it is, but not a conflict', async () => {
		const { wrapper, answers } = await mountWithConflict()
		const load = async (answer) => {
			wrapper.vm.load()
			answer(answers.at(-1))
			await flushPromises()
		}
		await load(({ reject }) => reject(new Error('timeout')))
		expect(wrapper.text()).toContain('Failed to load the font replacements')
		await load(({ resolve }) => resolve(list('r2', consolas)))
		expect(wrapper.text()).not.toContain('Failed to load the font replacements')
		expect(wrapper.text()).toContain('Your changes were not saved')
		expect(button(wrapper, 'Discard my changes and load the list again')).toBeDefined()
		// a request without an answer must not keep the rows locked
		expect(axios.get).toHaveBeenLastCalledWith(expect.stringContaining('/families'))
		expect(axios.get.mock.calls.at(-2)[1].timeout).toBeGreaterThan(30000)
	})

	it('has nothing to change before the list was loaded', async () => {
		axios.get.mockRejectedValue(new Error('timeout'))
		const wrapper = await mountLoaded()
		expect(wrapper.text()).toContain('Failed to load the font replacements')
		expect(button(wrapper, 'Add replacement').element.disabled).toBe(true)

		serve({ revision: 'r1', needsRegeneration: false, replacements: [garamond] })
		await wrapper.vm.load()
		expect(button(wrapper, 'Add replacement').element.disabled).toBe(false)
	})

	it('discards the changes also when the list is asked for once more in the meantime', async () => {
		const { wrapper, answers, discard } = await mountWithConflict()
		await discard()
		// after a regeneration, for example
		wrapper.vm.load()
		answers[1].resolve(list('r2', consolas))
		await flushPromises()
		expect(values(wrapper)).toEqual(['Consolas', 'Liberation Mono'])
		expect(names(wrapper)[0].element.disabled).toBe(false)
	})

	it('does not go back to an older answer after the list was loaded again', async () => {
		const { wrapper, answers, discard } = await mountWithConflict()
		wrapper.vm.load()
		await discard()
		answers[1].resolve(list('r2', consolas))
		await flushPromises()
		answers[0].resolve(list('r1', garamond, consolas))
		await flushPromises()
		expect(values(wrapper)).toEqual(['Consolas', 'Liberation Mono'])
		expect(wrapper.vm.revision).toBe('r2')
	})

	it('does not go back to an answer that was asked for before the list was saved', async () => {
		const wrapper = await mountLoaded()
		await names(wrapper)[0].setValue('Georgia')
		let answer
		axios.get.mockReturnValueOnce(new Promise((resolve) => { answer = resolve }))
		const loaded = wrapper.vm.load()
		const georgia = { ...garamond, font: 'Georgia', status: 'pending' }
		axios.put.mockResolvedValue({ data: { revision: 'r2', needsRegeneration: true, replacements: [georgia, consolas] } })
		await button(wrapper, 'Save').trigger('click')
		await flushPromises()
		answer({ data: { revision: 'r1', needsRegeneration: false, replacements: [garamond, consolas] } })
		await loaded
		await flushPromises()
		expect(values(wrapper)[0]).toBe('Georgia')
		expect(statuses(wrapper)).toEqual(['Not applied yet', 'Not applied yet'])
		expect(wrapper.vm.revision).toBe('r2')
	})

	it.each(['before', 'after'])('forgets a load that failed %s the list was saved', async (moment) => {
		const wrapper = await mountLoaded()
		await names(wrapper)[0].setValue('Georgia')
		let fail, saved
		axios.get.mockReturnValueOnce(new Promise((resolve, reject) => { fail = reject }))
		axios.put.mockReturnValueOnce(new Promise((resolve) => { saved = resolve }))
		const loaded = wrapper.vm.load()
		await button(wrapper, 'Save').trigger('click')
		const save = async () => {
			saved({ data: { revision: 'r2', needsRegeneration: true, replacements: [{ ...garamond, font: 'Georgia', status: 'pending' }, consolas] } })
			await flushPromises()
		}
		if (moment === 'after') await save()
		fail(new Error('timeout'))
		await loaded
		if (moment === 'before') await save()
		expect(wrapper.text()).not.toContain('Failed to load')
		expect(wrapper.text()).toContain('take effect after the next regeneration')
	})

	it.each(['before', 'after'])('shows the status after a regeneration that ended while saving, when it comes %s the answer to saving', async (moment) => {
		const wrapper = await mountLoaded()
		await wrapper.setProps({ regenerating: true })
		await names(wrapper)[0].setValue('Georgia')
		let answerSave, answerLoad
		axios.put.mockReturnValueOnce(new Promise((resolve) => { answerSave = resolve }))
		await button(wrapper, 'Save').trigger('click')

		const saved = (status) => ({ revision: 'r2', needsRegeneration: status === 'pending', replacements: [{ ...garamond, font: 'Georgia', status }, { ...consolas, status }] })
		serve(saved('active'))
		axios.get.mockReturnValueOnce(new Promise((resolve) => { answerLoad = resolve }))
		await wrapper.setProps({ regenerating: false })
		const answers = [() => answerLoad({ data: saved('active') }), () => answerSave({ data: saved('pending') })]
		for (const answer of moment === 'before' ? answers : answers.reverse()) {
			answer()
			await flushPromises()
		}
		expect(statuses(wrapper)).toEqual(['Active', 'Active'])
		expect(wrapper.text()).not.toContain('take effect after the next regeneration')
		expect(values(wrapper)[0]).toBe('Georgia')
	})

	it('keeps the list and what was typed when the document server is out of reach for a moment', async () => {
		const wrapper = await mountLoaded()
		await names(wrapper)[0].setValue('Georgia')
		serve({ available: false })
		await wrapper.setProps({ regenerating: true })
		await wrapper.setProps({ regenerating: false })
		await flushPromises()
		expect(values(wrapper)[0]).toBe('Georgia')
		expect(wrapper.text()).toContain('Failed to load the font replacements')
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

	it('keeps an empty row and a search when a regeneration ends, but shows a list that was changed elsewhere', async () => {
		const wrapper = await mountLoaded()
		await wrapper.setProps({ regenerating: true })
		await button(wrapper, 'Add replacement').trigger('click')
		await selects(wrapper)[0].vm.$emit('search', 'Just uploaded')
		const select = selects(wrapper)[0].element

		serve({ revision: 'r1', needsRegeneration: false, replacements: [garamond, { ...consolas, status: 'active' }] })
		await wrapper.setProps({ regenerating: false })
		await flushPromises()
		expect(values(wrapper)).toEqual(['Garamond', 'EB Garamond', 'Consolas', 'Liberation Mono', '', ''])
		expect(selects(wrapper)[0].element).toBe(select)
		expect(selects(wrapper)[0].props('options')).toContain('Just uploaded')
		expect(statuses(wrapper)).toEqual(['Active', 'Active', ''])

		serve({ revision: 'r2', needsRegeneration: false, replacements: [garamond] })
		await wrapper.setProps({ regenerating: true })
		await wrapper.setProps({ regenerating: false })
		await flushPromises()
		expect(values(wrapper)).toEqual(['Garamond', 'EB Garamond'])
	})
})
