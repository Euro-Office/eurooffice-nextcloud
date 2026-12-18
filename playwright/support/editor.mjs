/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { inflateRawSync } from 'node:zlib'
import { expect } from '@playwright/test'

/**
 * Open a file in the editor page of the app and wait until it can be edited
 *
 * @param {import('@playwright/test').Page} page the logged in page
 * @param {number} fileId the file id
 * @return {Promise<import('@playwright/test').Frame>} the editor frame
 */
export async function openEditor(page, fileId) {
	await page.goto(`apps/eurooffice/${fileId}`)
	const frame = await (await page.waitForSelector('iframe[name="frameEditor"]')).contentFrame()
	await frame.waitForFunction(() => window.Asc?.editor?.isDocumentLoadComplete && window.Asc.editor.canEdit(), null, { timeout: 90_000 })
	return frame
}

/**
 * Insert text at the cursor through the editor API, as a paste would, and wait
 * until the document server has the change
 *
 * @param {import('@playwright/test').Frame} frame the editor frame
 * @param {string} text the text
 */
export async function insertText(frame, text) {
	// The paste applies asynchronously, then the editor sends it to the document
	// server. Listen before pasting, so a quick round trip isn't missed.
	await frame.evaluate((text) => {
		const api = window.Asc.editor
		window.e2eEdited = false
		api.asc_registerCallback('asc_onDocumentModifiedChanged', () => {
			window.e2eEdited ||= api.isDocumentModified()
		})
		api.asc_PasteData(window.AscCommon.c_oAscClipboardDataFormat.Text, text)
	}, text)
	await frame.waitForFunction(() => window.e2eEdited && !window.Asc.editor.isDocumentModified(), null, { timeout: 30_000 })
}

/**
 * Close the editor: the document server saves once the last editor left
 *
 * @param {import('@playwright/test').Page} page the page showing the editor
 */
export async function closeEditor(page) {
	await page.goto('about:blank')
}

/**
 * Download a file through WebDAV
 *
 * @param {import('@playwright/test').Page} page the logged in page
 * @param {string} userId the owner
 * @param {string} path the path in the owner's root folder
 * @return {Promise<Buffer>}
 */
export async function download(page, userId, path) {
	const response = await page.request.get(`../remote.php/dav/files/${userId}/${encodeURI(path)}`, { failOnStatusCode: true })
	return response.body()
}

/**
 * Wait until the saved file contains the text
 *
 * @param {import('@playwright/test').Page} page the logged in page
 * @param {string} userId the owner
 * @param {string} path the path in the owner's root folder
 * @param {string} entry the zip entry holding the text, e.g. word/document.xml
 * @param {string} text the text
 */
export async function expectSaved(page, userId, path, entry, text) {
	await expect.poll(async () => unzip(await download(page, userId, path))[entry], { timeout: 90_000 }).toContain(text)
}

/**
 * The file names in the owner's root folder
 *
 * @param {import('@playwright/test').Page} page the logged in page
 * @param {string} userId the owner
 * @return {Promise<string[]>}
 */
export async function listFiles(page, userId) {
	const response = await page.request.fetch(`../remote.php/dav/files/${userId}/`, {
		method: 'PROPFIND',
		headers: { Depth: '1' },
		failOnStatusCode: true,
	})
	return [...(await response.text()).matchAll(/<d:href>[^<]*\/([^/<]+)<\/d:href>/g)].map((match) => decodeURIComponent(match[1]))
}

/**
 * The entries of an OOXML file as text
 *
 * @param {Buffer} zip the file
 * @return {Record<string, string>} entry name to content
 */
export function unzip(zip) {
	// ponytail: reads the central directory only, no zip64 (fine for test files)
	const end = zip.lastIndexOf(Buffer.from('PK\x05\x06', 'latin1'))
	const entries = {}
	let pos = zip.readUInt32LE(end + 16)
	for (let i = zip.readUInt16LE(end + 10); i > 0; i--) {
		const nameLength = zip.readUInt16LE(pos + 28)
		const name = zip.toString('utf8', pos + 46, pos + 46 + nameLength)
		const local = zip.readUInt32LE(pos + 42)
		const start = local + 30 + zip.readUInt16LE(local + 26) + zip.readUInt16LE(local + 28)
		const data = zip.subarray(start, start + zip.readUInt32LE(pos + 20))
		entries[name] = (zip.readUInt16LE(pos + 10) === 8 ? inflateRawSync(data) : data).toString()
		pos += 46 + nameLength + zip.readUInt16LE(pos + 30) + zip.readUInt16LE(pos + 32)
	}
	return entries
}
