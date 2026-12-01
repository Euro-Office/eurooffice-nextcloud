/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH or an Nextcloud affiliate company and Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Markdown to HTML, for Assistant results on their way into a document.
 *
 * Language models answer in markdown, and pasting that as plain text throws away
 * headings, lists and emphasis. The editors insert HTML via
 * pluginMethod_PasteHtml, so convert here, on the Nextcloud origin, before handing
 * the result over.
 *
 * Deliberately dependency-free and escape-first: every character is escaped before
 * any markup is produced, so model output cannot inject HTML.
 */

/**
 * Escape text for safe inclusion in HTML.
 *
 * @param {string} s raw text
 * @return {string} escaped text
 */
function esc(s) {
	return String(s)
		.replace(/&/g, '&amp;')
		.replace(/</g, '&lt;')
		.replace(/>/g, '&gt;')
		.replace(/"/g, '&quot;')
}

/**
 * Convert the subset of Markdown that language models actually emit into HTML.
 *
 * This is deliberately a small, strict converter rather than a full Markdown
 * library: every character of the model's output is escaped first and we only
 * ever emit tags that we generate ourselves. Raw HTML in the model output is
 * therefore inert, which means the result needs no sanitiser and adds no
 * dependency. Anything unrecognised degrades to a plain paragraph.
 *
 * @param {string} md model output, possibly containing Markdown
 * @return {string} HTML suitable for pluginMethod_PasteHtml
 */
export function markdownToHtml(md) {
	const lines = String(md ?? '').replace(/\r\n?/g, '\n').split('\n')
	const out = []
	let listType = null
	let para = []
	let inFence = false
	let fence = []

	const flushPara = () => {
		if (para.length) {
			out.push('<p>' + inline(para.join(' ')) + '</p>')
			para = []
		}
	}
	const flushList = () => {
		if (listType) {
			out.push('</' + listType + '>')
			listType = null
		}
	}

	for (const line of lines) {
		if (/^\s*```/.test(line)) {
			if (inFence) {
				out.push('<pre><code>' + esc(fence.join('\n')) + '</code></pre>')
				fence = []
				inFence = false
			} else {
				flushPara()
				flushList()
				inFence = true
			}
			continue
		}
		if (inFence) {
			fence.push(line)
			continue
		}

		const heading = line.match(/^(#{1,6})\s+(.*)$/)
		if (heading) {
			flushPara()
			flushList()
			const level = heading[1].length
			out.push('<h' + level + '>' + inline(heading[2]) + '</h' + level + '>')
			continue
		}

		const bullet = line.match(/^\s*[-*+]\s+(.*)$/)
		const numbered = line.match(/^\s*\d+[.)]\s+(.*)$/)
		if (bullet || numbered) {
			flushPara()
			const wanted = bullet ? 'ul' : 'ol'
			if (listType !== wanted) {
				flushList()
				out.push('<' + wanted + '>')
				listType = wanted
			}
			out.push('<li>' + inline((bullet || numbered)[1]) + '</li>')
			continue
		}

		if (/^\s*$/.test(line)) {
			flushPara()
			flushList()
			continue
		}

		flushList()
		para.push(line.trim())
	}

	if (inFence && fence.length) {
		out.push('<pre><code>' + esc(fence.join('\n')) + '</code></pre>')
	}
	flushPara()
	flushList()

	return out.join('')
}

/**
 * Inline Markdown (bold, italic, code, links) on already-escaped text.
 *
 * @param {string} text one logical line
 * @return {string} HTML fragment
 */
function inline(text) {
	// The placeholders below are private-use code points. Drop any that the model
	// emitted itself, so they can never collide with a placeholder.
	let s = esc(String(text).replace(/[\uE000\uE001]/g, ''))
	// Code spans first so their contents are not further transformed.
	const codes = []
	s = s.replace(/`([^`]+)`/g, (_m, code) => {
		codes.push(code)
		return '\uE000' + (codes.length - 1) + '\uE000'
	})
	// Then links, so emphasis cannot reach into a URL ("/_foo_" or "a*b*c").
	// Only http(s); the URL is already escaped, so quotes cannot break out. The
	// link text is bounded so a long run of "[" cannot make the match quadratic.
	const links = []
	s = s.replace(/\[([^\][]{1,500})\]\((https?:\/\/[^)\s]+)\)/g, (_m, label, url) => {
		links.push('<a href="' + url + '">' + emphasis(label) + '</a>')
		return '\uE001' + (links.length - 1) + '\uE001'
	})
	s = emphasis(s)
	s = s.replace(/\uE001(\d+)\uE001/g, (_m, i) => links[Number(i)])
	s = s.replace(/\uE000(\d+)\uE000/g, (_m, i) => '<code>' + codes[Number(i)] + '</code>')
	return s
}

/**
 * Bold and italic. As in Markdown, the text right inside the markers must not
 * start or end with a space, so "2 * 3 * 4" stays as it is, and underscores
 * only count at word boundaries, so file_name_value and a__b__c keep them.
 *
 * @param {string} s already-escaped text
 * @return {string} HTML fragment
 */
function emphasis(s) {
	s = s.replace(/\*\*([^*\s](?:[^*]*[^*\s])?)\*\*/g, '<b>$1</b>')
	s = s.replace(/(^|[^\w])__([^_\s](?:[^_]*[^_\s])?)__(?!\w)/g, '$1<b>$2</b>')
	s = s.replace(/(^|[^*])\*([^*\s](?:[^*]*[^*\s])?)\*/g, '$1<i>$2</i>')
	s = s.replace(/(^|[^\w])_([^_\s](?:[^_]*[^_\s])?)_(?!\w)/g, '$1<i>$2</i>')
	return s
}
