/**
 * SPDX-FileCopyrightText: 2026 Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import axios from '@nextcloud/axios'
import { flushPromises, mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import FontManager from './FontManager.vue'

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() } }))

it('updates the status of the font replacements after a font is uploaded or deleted', async () => {
	let status = 'replacement-missing'
	axios.get.mockImplementation(async (url) => {
		if (url.endsWith('/replacements')) {
			return { data: { revision: 'r1', needsRegeneration: false, replacements: [{ font: 'Garamond', replacement: 'EB Garamond', status }] } }
		}
		return { data: { families: [], status: 'idle', fonts: [{ name: 'EBGaramond.ttf', size: 1 }] } }
	})
	const wrapper = mount(FontManager)
	await flushPromises()
	const text = () => wrapper.find('.font-replacements__status').text()
	expect(text()).toBe('Replacement not installed')

	status = 'pending'
	const input = wrapper.find('input[type=file]')
	Object.defineProperty(input.element, 'files', { value: [new File(['x'], 'EBGaramond.ttf')] })
	await input.trigger('change')
	await flushPromises()
	expect(text()).toBe('Not applied yet')

	status = 'replacement-missing'
	await wrapper.find('.font-manager__item button').trigger('click')
	await flushPromises()
	expect(text()).toBe('Replacement not installed')
})

it('keeps the page and what was typed when the document server is out of reach for a moment', async () => {
	let isReachable = false
	const garamond = { font: 'Garamond', replacement: 'EB Garamond', status: 'active' }
	axios.get.mockImplementation(async (url) => {
		if (url.endsWith('/status') || url.endsWith('/families')) return { data: { families: [], status: 'idle' } }
		if (!isReachable) return { data: { available: false, fonts: [] } }
		return { data: { revision: 'r1', needsRegeneration: false, replacements: [garamond], fonts: [{ name: 'EBGaramond.ttf', size: 1 }] } }
	})
	// without the AdminPanel there is nothing to manage
	const unavailable = mount(FontManager)
	await flushPromises()
	expect(unavailable.text()).toContain('requires the AdminPanel service')
	expect(unavailable.find('input[type=file]').exists()).toBe(false)

	isReachable = true
	const wrapper = mount(FontManager)
	await flushPromises()
	await wrapper.find('tbody input').setValue('Georgia')

	isReachable = false
	const input = wrapper.find('input[type=file]')
	Object.defineProperty(input.element, 'files', { value: [new File(['x'], 'Gelasio.ttf')] })
	await input.trigger('change')
	await flushPromises()
	expect(wrapper.find('tbody input').element.value).toBe('Georgia')
	expect(wrapper.find('.font-manager__item-name').text()).toBe('EBGaramond.ttf')
	expect(wrapper.text()).toContain('Failed to load fonts')
	expect(wrapper.text()).toContain('Failed to load the font replacements')
})

it('has nothing to type in before the AdminPanel has answered', async () => {
	let answer
	const garamond = { font: 'Garamond', replacement: 'EB Garamond', status: 'active' }
	axios.get.mockImplementation((url) => {
		if (url.endsWith('/fonts')) return new Promise((resolve) => { answer = resolve })
		return Promise.resolve({ data: { families: [], status: 'idle', revision: 'r1', needsRegeneration: false, replacements: [garamond] } })
	})
	const wrapper = mount(FontManager)
	await flushPromises()
	// an answer that the AdminPanel is not there would remove it
	expect(wrapper.find('tbody input').exists()).toBe(false)
	answer({ data: { fonts: [] } })
	await flushPromises()
	expect(wrapper.find('tbody input').element.value).toBe('Garamond')
})

it('does not take an answer about an earlier regeneration for the result of the next one', async () => {
	const answers = []
	axios.post.mockResolvedValue({ data: {} })
	axios.get.mockResolvedValue({ data: { fonts: [], families: [], status: 'idle', revision: 'r1', needsRegeneration: false, replacements: [] } })
	const wrapper = mount(FontManager)
	await flushPromises()
	axios.get.mockImplementation((url) => url.endsWith('/status')
		? new Promise((resolve) => answers.push((status) => resolve({ data: { status } })))
		: Promise.resolve({ data: { families: [], revision: 'r1', needsRegeneration: false, replacements: [] } }))
	const regenerate = wrapper.find('.font-manager__upload button')

	vi.useFakeTimers()
	try {
		await regenerate.trigger('click')
		await vi.advanceTimersByTimeAsync(7000)
		// one question at a time
		expect(answers).toHaveLength(1)

		// the page is told in another way that it is done, and the next one is started
		wrapper.vm.stopPolling()
		wrapper.vm.regenerating = false
		await wrapper.vm.$nextTick()
		await regenerate.trigger('click')
		answers[0]('done')
		await vi.advanceTimersByTimeAsync(2100)
		expect(regenerate.element.disabled).toBe(true)
		expect(wrapper.text()).not.toContain('completed successfully')

		// its own answers count
		expect(answers).toHaveLength(2)
		answers[1]('running')
		await vi.advanceTimersByTimeAsync(2100)
		answers[2]('done')
		await vi.advanceTimersByTimeAsync(10)
		expect(wrapper.text()).toContain('completed successfully')
		await vi.advanceTimersByTimeAsync(7000)
		expect(answers).toHaveLength(3)
	} finally {
		vi.useRealTimers()
		wrapper.unmount()
	}
})

it('asks again when the status is not answered, and no longer once the page is closed', async () => {
	const status = []
	axios.post.mockResolvedValue({ data: {} })
	axios.get.mockImplementation((url, options) => url.endsWith('/status')
		? new Promise((resolve, reject) => status.push({ options, reject, answer: () => resolve({ data: { status: 'running' } }) }))
		: Promise.resolve({ data: { fonts: [], families: [], revision: 'r1', needsRegeneration: false, replacements: [] } }))
	vi.useFakeTimers()
	try {
		// a regeneration was started before the page was opened
		const wrapper = mount(FontManager)
		await vi.advanceTimersByTimeAsync(10)
		status[0].answer()
		await vi.advanceTimersByTimeAsync(2100)
		expect(status).toHaveLength(2)
		expect(status[1].options.timeout).toBeGreaterThan(30000)
		status[1].reject(new Error('timeout'))
		await vi.advanceTimersByTimeAsync(2100)
		expect(status).toHaveLength(3)
		wrapper.unmount()
		status[2].answer()
		await vi.advanceTimersByTimeAsync(9000)
		expect(status).toHaveLength(3)

		// the first answer comes after the page was closed
		const closed = mount(FontManager)
		await vi.advanceTimersByTimeAsync(10)
		closed.unmount()
		status[3].answer()
		await vi.advanceTimersByTimeAsync(9000)
		expect(status).toHaveLength(4)
	} finally {
		vi.useRealTimers()
	}
})

it('does not ask for the status when the page is closed before the fonts are loaded', async () => {
	let answer
	axios.get.mockReset()
	axios.get.mockImplementation((url) => url.endsWith('/fonts')
		? new Promise((resolve) => { answer = resolve })
		: Promise.resolve({ data: { status: 'running' } }))
	const wrapper = mount(FontManager)
	wrapper.unmount()
	answer({ data: { fonts: [] } })
	await flushPromises()
	expect(axios.get).toHaveBeenCalledOnce()
})

it('follows a running regeneration when starting another one fails', async () => {
	const status = []
	let fail
	axios.post.mockImplementation(() => new Promise((resolve, reject) => { fail = reject }))
	axios.get.mockImplementation((url) => url.endsWith('/status')
		? new Promise((resolve) => status.push((value) => resolve({ data: { status: value } })))
		: Promise.resolve({ data: { fonts: [], families: [], revision: 'r1', needsRegeneration: false, replacements: [] } }))
	vi.useFakeTimers()
	const wrapper = mount(FontManager)
	try {
		await vi.advanceTimersByTimeAsync(10)
		const regenerate = wrapper.find('.font-manager__upload button')
		await regenerate.trigger('click')
		// the page only hears now that one was running already
		status[0]('running')
		await vi.advanceTimersByTimeAsync(10)
		fail(new Error('already running'))
		await vi.advanceTimersByTimeAsync(10)
		expect(wrapper.text()).toContain('Regeneration failed')

		expect(status).toHaveLength(2)
		status[1]('running')
		await vi.advanceTimersByTimeAsync(2100)
		expect(regenerate.element.disabled).toBe(true)
		expect(status).toHaveLength(3)
		status[2]('done')
		await vi.advanceTimersByTimeAsync(10)
		expect(wrapper.text()).toContain('completed successfully')
		expect(regenerate.element.disabled).toBe(false)

		// not once the page is closed
		await regenerate.trigger('click')
		wrapper.unmount()
		fail(new Error('already running'))
		await vi.advanceTimersByTimeAsync(9000)
		expect(status).toHaveLength(3)
	} finally {
		vi.useRealTimers()
		wrapper.unmount()
	}
})
