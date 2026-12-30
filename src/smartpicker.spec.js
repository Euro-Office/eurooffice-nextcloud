/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { getLinkWithPicker } from '@nextcloud/vue/components/NcRichText'
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { handleSmartPickerRequest } from './smartpicker.js'

vi.mock('@nextcloud/vue/components/NcRichText', () => ({
	getLinkWithPicker: vi.fn(),
	getProvider: vi.fn((id) => ({ id })),
	getProviders: vi.fn(() => []),
	searchProvider: vi.fn(() => []),
}))

const PROVIDER_ID = 'create-new-deck-card'
const CONTEXT_TEXT = 'Book the venue for the launch'
const CARD_LINK = 'https://cloud.example.org/apps/deck/card/58'

/**
 * How the caller reaches the editor, as editor.js and listener.js pass it in
 */
function fakeTarget() {
	return {
		isInsideViewer: () => false,
		insertLink: vi.fn(),
		insertResult: vi.fn(),
		cancel: vi.fn(),
	}
}

beforeEach(() => {
	vi.clearAllMocks()
	getLinkWithPicker.mockResolvedValue(CARD_LINK)
})

describe('handleSmartPickerRequest', () => {
	it('hands the text in front of the "/" to the picker', async () => {
		const target = fakeTarget()

		await handleSmartPickerRequest({
			selectedText: '',
			source: 'toolbar',
			providerId: PROVIDER_ID,
			contextText: CONTEXT_TEXT,
			target,
		})

		expect(getLinkWithPicker).toHaveBeenCalledWith(PROVIDER_ID, false, CONTEXT_TEXT)
		expect(target.insertLink).toHaveBeenCalledWith(CARD_LINK)
	})

	it('opens the picker without a text when the editor sent none', async () => {
		await handleSmartPickerRequest({
			selectedText: '',
			source: 'toolbar',
			providerId: PROVIDER_ID,
			contextText: '',
			target: fakeTarget(),
		})

		expect(getLinkWithPicker).toHaveBeenCalledWith(PROVIDER_ID, false, undefined)
	})
})

describe('picker request relayed to the Files page', () => {
	let frame

	beforeAll(async () => {
		globalThis.OCA = {}
		await import('./listener.js')
	})

	beforeEach(() => {
		frame = document.createElement('iframe')
		frame.id = 'euroofficeViewerFrame'
		document.body.appendChild(frame)
		OCA.Eurooffice.frameSelector = '#euroofficeViewerFrame'
	})

	afterEach(() => {
		frame.remove()
	})

	it('hands the text from the editor frame to the picker', async () => {
		const insertLink = vi.spyOn(OCA.Eurooffice, 'onInsertLink').mockImplementation(() => {})

		window.dispatchEvent(new MessageEvent('message', {
			source: frame.contentWindow,
			data: {
				method: 'editorRequestSmartPicker',
				param: { selectedText: '', source: 'toolbar', providerId: PROVIDER_ID, contextText: CONTEXT_TEXT },
			},
		}))

		await vi.waitFor(() => expect(insertLink).toHaveBeenCalledWith(CARD_LINK))
		expect(getLinkWithPicker).toHaveBeenCalledWith(PROVIDER_ID, true, CONTEXT_TEXT)
	})
})
