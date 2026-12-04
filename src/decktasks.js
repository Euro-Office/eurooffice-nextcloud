/**
 * SPDX-FileCopyrightText: 2026 Euro-Office contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/*
 * Assign a task from inside the document, without leaving it.
 *
 * Typing "/" in the editor opens its provider menu. Once a Deck board is
 * chosen for the document, the menu offers "Assign task to <name>" for every
 * member of that board. Picking one creates a card in the list stored with the
 * board (its first one when the board was chosen in the menu), assigns it to
 * that person and puts a link to the card where the "/" was typed. No dialog
 * opens: the card title is the sentence the user was writing, which the editor
 * sends along with the request.
 *
 * The board belongs to the document. Until one is chosen the menu offers a
 * single entry, "Assign a task", and picking it brings up the user's boards
 * in the same menu; the choice is stored with the file, so everybody who
 * edits it afterwards gets the people of that board straight away.
 *
 * Runs in the connector page only, never in the surrounding Files page: it
 * needs no modal, and the connector page is the one that always exists, whether
 * the editor is embedded in the Viewer or opened in its own tab.
 *
 * Deck is used through its HTTP API, so this page stays independent of Deck's
 * PHP classes and Deck applies its own permission checks.
 */

import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { generateAvatarUrl, generateOcsUrl, generateUrl, imagePath } from '@nextcloud/router'

/** Prefix of the provider ids this module owns in the editor's "/" menu. */
const PROVIDER_PREFIX = 'eurooffice-deck-task:'

/** Shown while the document has no board: leads to the board list. */
const START_ID = PROVIDER_PREFIX + 'start'

/** Shown next to the people: leads to the board list as well. */
const SWITCH_ID = PROVIDER_PREFIX + 'switch'

/** One entry per board member; the user id follows. */
const USER_PREFIX = PROVIDER_PREFIX + 'user:'

/** One entry per board in the follow-up list; the board id follows. */
const BOARD_PREFIX = PROVIDER_PREFIX + 'board:'

/** Deck stores a card title in a 255 character column. */
const TITLE_MAX_LENGTH = 255

/** Enough to pick from by typing; a longer menu is slower to read than to filter. */
const MAX_ENTRIES = 50

/** Deck's own value for "the participant is a user" (Assignment::TYPE_USER). */
const PARTICIPANT_TYPE_USER = 0

const OCS_OPTIONS = { headers: { 'OCS-APIRequest': 'true' }, params: { format: 'json' } }

/** No escaping: these strings end up as plain text in the editor, never as HTML. */
const PLAIN = { escape: false }

/** The document's board once it is loaded and usable, else null. */
let board = null

/** The one attempt to load the board stored for the document. */
let boardRequest = null

/**
 * What the server says about tasks for this document.
 *
 * @return {{target: ?{boardId: number, stackId: number}}|null} null when the feature is off
 */
function getTaskConfig() {
	return loadState('eurooffice', 'deck-task-config', null)
}

/**
 * The editor runs in a frame from another origin, where a root-relative
 * address would resolve against the document server.
 *
 * @param {string} path root-relative address in this Nextcloud
 * @return {string} the absolute address
 */
function absoluteUrl(path) {
	return new URL(path, window.location.origin).href
}

/**
 * @param {string} text a label
 * @return {Array<string>} its words, for the editor to match a query against
 */
function words(text) {
	return text.split(/\s+/).filter(Boolean)
}

/** @return {Array<string>} the words every task entry is found by */
function taskKeywords() {
	// TRANSLATORS Search keyword, never shown: typing its first letters after "/" in the editor finds the entries for assigning a task. One word.
	return [t('eurooffice', 'Task'), 'task', 'todo']
}

/**
 * An error whose text is meant for the user.
 *
 * @param {string} message translated text to show
 * @return {Error} the error, marked for handleTaskRequest
 */
function userError(message) {
	const error = new Error(message)
	error.userMessage = message
	return error
}

/**
 * Read a board from Deck and shape it for this module.
 *
 * Deck only assigns members of the card's board, so the member list is exactly
 * the set that cannot fail later.
 *
 * @param {number} boardId the board
 * @param {number} [stackId] the list tasks go to; the first one when left out
 * @return {Promise<object>} {id, title, stackId, stackTitle, members}; rejects when unusable
 */
async function fetchBoard(boardId, stackId) {
	const url = generateOcsUrl('apps/deck/api/v1.0/board/{boardId}', { boardId })
	const data = (await axios.get(url, OCS_OPTIONS)).data?.ocs?.data
	if (!data?.id) {
		throw new Error('Deck returned no board')
	}
	const title = String(data.title)

	// Leftmost first: that is where a board keeps what is still to do.
	const stacks = (data.stacks ?? [])
		.filter((stack) => stack?.id && !stack.deletedAt)
		.sort((a, b) => (a.order ?? 0) - (b.order ?? 0))
	const stack = stacks.find((candidate) => candidate.id === stackId) ?? stacks[0]
	if (!stack) {
		// TRANSLATORS Error message. {board} is the title of a Deck board; a list is one column of cards on it.
		throw userError(t('eurooffice', 'The board "{board}" has no list to put tasks in', { board: title }, undefined, PLAIN))
	}

	const members = (data.users ?? [])
		.filter((user) => user?.uid && (user.type ?? PARTICIPANT_TYPE_USER) === PARTICIPANT_TYPE_USER)
		.map((user) => ({ uid: String(user.uid), displayName: String(user.displayname || user.uid) }))
		.sort((a, b) => a.displayName.localeCompare(b.displayName))
		.slice(0, MAX_ENTRIES)

	return { id: data.id, title, stackId: stack.id, stackTitle: String(stack.title), members }
}

/**
 * The boards the user can add cards to.
 *
 * @return {Promise<Array>} [{id, title}]
 */
async function fetchWritableBoards() {
	const url = generateOcsUrl('apps/deck/api/v1.0/boards')
	const boards = (await axios.get(url, OCS_OPTIONS)).data?.ocs?.data ?? []
	return boards
		.filter((candidate) => candidate?.id && !candidate.archived && !candidate.deletedAt
			&& candidate.permissions?.PERMISSION_EDIT)
		.map((candidate) => ({ id: candidate.id, title: String(candidate.title) }))
		.sort((a, b) => a.title.localeCompare(b.title))
		.slice(0, MAX_ENTRIES)
}

/**
 * Load the board stored for this document into `board`.
 *
 * A board the user cannot read counts as none: the user is then offered a
 * choice, exactly as in a document that never had a board.
 *
 * @return {Promise<?object>} the board, null when there is none to use
 */
async function loadStoredBoard() {
	const target = getTaskConfig()?.target
	if (target) {
		try {
			board = await fetchBoard(target.boardId, target.stackId)
		} catch (error) {
			console.warn('[EO tasks] the task board of this document is not usable:', error?.message || error)
		}
	}
	return board
}

/**
 * Load the board that is set for this document, if there is one. Safe to call
 * early and often: the request is made once.
 *
 * @return {Promise<?object>} the board, null when there is none to use
 */
export function loadTaskBoard() {
	boardRequest ??= loadStoredBoard()
	return boardRequest
}

/** @return {string} address of Deck's icon */
function deckIconUrl() {
	return absoluteUrl(imagePath('deck', 'deck-dark.svg'))
}

/**
 * One entry per board member.
 *
 * keywords lets a recent editor match a query against the start of a word
 * rather than anywhere in the title, so "/ben" finds Ben and not every entry
 * whose shared label happens to contain those letters. Older editors ignore
 * the key and match on the title.
 *
 * @return {Array} [{id, title, icon_url, keywords}]
 */
function memberEntries() {
	const shared = taskKeywords()
	return (board?.members ?? []).map(({ uid, displayName }) => ({
		id: USER_PREFIX + uid,
		// TRANSLATORS Entry in the editor's "/" menu, one per person. {user} is the display name. Keep it short, the menu is narrow.
		title: t('eurooffice', 'Assign task to {user}', { user: displayName }, undefined, PLAIN),
		icon_url: absoluteUrl(generateAvatarUrl(uid)),
		keywords: [...words(displayName), uid, ...shared],
	}))
}

/**
 * One entry per board, for the follow-up list.
 *
 * @param {Array} boards [{id, title}]
 * @return {Array} [{id, title, icon_url, keywords}]
 */
function boardEntries(boards) {
	const icon = deckIconUrl()
	return boards.map(({ id, title }) => ({
		id: BOARD_PREFIX + id,
		// TRANSLATORS Entry in the editor's "/" menu for choosing a Deck board. {board} is the title of the board.
		title: t('eurooffice', 'Board: {board}', { board: title }, undefined, PLAIN),
		icon_url: icon,
		keywords: words(title),
	}))
}

/**
 * The entries for the editor's standing "/" menu, from what is loaded so far.
 *
 * Synchronous on purpose: the provider list is pushed to the editor at several
 * moments and must never wait. Call loadTaskBoard() and push again when it
 * resolves.
 *
 * @return {Array} [{id, title, icon_url, keywords}]
 */
export function listTaskProviders() {
	if (!getTaskConfig()) {
		return []
	}
	if (!board) {
		return [{
			id: START_ID,
			// TRANSLATORS Entry in the editor's "/" menu while no Deck board is chosen for the document. Picking it lists the boards.
			title: t('eurooffice', 'Assign a task …'),
			icon_url: deckIconUrl(),
			keywords: taskKeywords(),
		}]
	}
	// TRANSLATORS Entry in the editor's "/" menu for choosing another Deck board for this document. Each of its words is also a search keyword.
	const switchLabel = t('eurooffice', 'Change task board')
	return [
		...memberEntries(),
		{
			id: SWITCH_ID,
			// TRANSLATORS {action} is the translation of "Change task board", {board} the title of the Deck board in use.
			title: t('eurooffice', '{action} (now: {board})', { action: switchLabel, board: board.title }, undefined, PLAIN),
			icon_url: deckIconUrl(),
			// The words of the label itself, so the entry is found by what it
			// says in the user's language. "board" alone would not do: Deck's
			// own search provider is listed first and starts with the same word.
			keywords: [...words(switchLabel), 'board', 'switch'],
		},
	]
}

/**
 * Whether a provider id from the editor is one of ours.
 *
 * @param {string} providerId the id the editor sent
 * @return {boolean} true when this module has to serve the request
 */
export function isTaskProvider(providerId) {
	return typeof providerId === 'string' && providerId.startsWith(PROVIDER_PREFIX)
}

/**
 * Turn what the user wrote in front of the trigger into a card title.
 *
 * @param {string} contextText the sentence in front of the trigger, already without it
 * @return {string} the title, '' when nothing usable is left
 */
function titleFromContext(contextText) {
	const title = contextText.replace(/\s+/g, ' ').trim()
	if (title.length <= TITLE_MAX_LENGTH) {
		return title
	}
	return title.slice(0, TITLE_MAX_LENGTH - 1).trimEnd() + '…'
}

/**
 * Serve one pick from the editor's menu.
 *
 * @param {object} request what the editor sent and how to answer it
 * @param {string} request.providerId the menu entry that was picked
 * @param {?string} request.contextText the sentence in front of the trigger: '' when nothing is
 *        written there, null when the editor cannot tell
 * @param {object} request.file the open document: {id, name}
 * @param {object} request.target how to reach the editor: {insertLink({url, text}),
 *        cancel(), showMessage(text, type), refresh()} and reopen(providers), which is
 *        null when the editor cannot show a follow-up list
 * @return {Promise<void>}
 */
export async function handleTaskRequest(request) {
	const { providerId, target } = request
	try {
		if (providerId === START_ID) {
			// The board may have arrived after the menu was built.
			await loadTaskBoard()
			if (board && target.reopen) {
				target.reopen(memberEntries())
			} else {
				await offerBoards(target)
			}
		} else if (providerId === SWITCH_ID) {
			await offerBoards(target)
		} else if (providerId.startsWith(BOARD_PREFIX)) {
			await chooseBoard(Number(providerId.slice(BOARD_PREFIX.length)), request)
		} else if (providerId.startsWith(USER_PREFIX)) {
			await createTask(providerId.slice(USER_PREFIX.length), request)
		} else {
			target.cancel()
		}
	} catch (error) {
		console.error('[EO tasks] request failed', providerId, error)
		// Release the editor's pending request, or the "/" text would be
		// deleted by whatever is inserted next.
		target.cancel()
		// TRANSLATORS Error message when a step of assigning a task from the document failed, so that no Deck card was created.
		target.showMessage(error?.userMessage ?? t('eurooffice', 'The task could not be created'), 'error')
	}
}

/**
 * Show the user's boards in the editor's menu.
 *
 * @param {object} target see handleTaskRequest
 * @return {Promise<void>}
 */
async function offerBoards(target) {
	if (!target.reopen) {
		// Only the document editor can show a follow-up list so far.
		// TRANSLATORS Error message in spreadsheets and presentations, where the Deck board cannot be chosen.
		throw userError(t('eurooffice', 'The task board can only be chosen in a text document'))
	}
	const boards = await fetchWritableBoards()
	if (!boards.length) {
		// TRANSLATORS Error message. Deck is the name of a Nextcloud app and is not translated.
		throw userError(t('eurooffice', 'You have no Deck board to add tasks to'))
	}
	target.reopen(boardEntries(boards))
}

/**
 * Make a board the document's task board and go on to its people.
 *
 * Only reached from the follow-up list, so the editor can show another one.
 *
 * @param {number} boardId the board that was picked
 * @param {object} request see handleTaskRequest
 * @return {Promise<void>}
 */
async function chooseBoard(boardId, request) {
	const { file, target } = request
	const chosen = await fetchBoard(boardId)

	const response = await axios.post(generateUrl('/apps/eurooffice/ajax/tasktarget'), {
		fileId: file.id,
		boardId: chosen.id,
		stackId: chosen.stackId,
	})
	if (response.data?.error) {
		throw userError(response.data.error)
	}

	board = chosen
	// The standing menu now lists this board's people ...
	target.refresh()
	// ... and so does the one the user is in the middle of.
	target.reopen(memberEntries())
	// TRANSLATORS Confirmation after choosing a board. {board} is the title of the Deck board, {list} the title of the column new cards go to.
	target.showMessage(t('eurooffice', 'Tasks from this document now go to "{board}", list "{list}"', { board: board.title, list: board.stackTitle }, undefined, PLAIN))
}

/**
 * Create the card, assign it and put the link into the document.
 *
 * @param {string} uid the board member to assign
 * @param {object} request see handleTaskRequest
 * @return {Promise<void>}
 */
async function createTask(uid, request) {
	const { contextText, file, target } = request
	const assignee = board?.members.find((candidate) => candidate.uid === uid)
	if (!assignee) {
		throw new Error('Unknown assignee ' + uid)
	}

	// The task is what the user wrote in front of the "/". On an empty line
	// there is none yet, and a card with a made-up title helps nobody: say how
	// it works instead. The "/" and what was typed after it stay, as after
	// any pick that inserts nothing.
	const written = contextText === null ? null : titleFromContext(contextText)
	if (written === '') {
		target.cancel()
		// TRANSLATORS Message when a person is picked from the editor's "/" menu on a line without text. The text in front of the "/" becomes the task.
		target.showMessage(t('eurooffice', 'Write the task first, then type "/" and the name'), 'error')
		return
	}

	// An editor that cannot tell what was written still gets a task worth
	// having: it links back to the document, so the assignee can see what it
	// is about.
	const title = written
		// TRANSLATORS Title of a Deck card created from an editor that cannot tell which text the task belongs to, such as a spreadsheet. {file} is the name of the document.
		?? t('eurooffice', 'Task from {file}', { file: file.name }, undefined, PLAIN)
	const fileUrl = absoluteUrl(generateUrl('/f/{fileId}', { fileId: file.id }))

	const response = await axios.post(generateOcsUrl('apps/deck/api/v1.0/cards'), {
		title,
		boardId: board.id,
		stackId: board.stackId,
		// Deck renders the description as markdown.
		// TRANSLATORS Description of a Deck card. {file} becomes a link labelled with the name of the document.
		description: t('eurooffice', 'Created from the document {file}', { file: `[${escapeMarkdownLabel(file.name)}](${fileUrl})` }, undefined, PLAIN),
		users: [{ id: assignee.uid, type: PARTICIPANT_TYPE_USER }],
	}, OCS_OPTIONS)

	const cardId = response.data?.ocs?.data?.id
	if (!cardId) {
		throw new Error('Deck returned no card id')
	}

	target.insertLink({
		url: absoluteUrl(generateUrl('/apps/deck/card/{cardId}', { cardId })),
		text: '@' + assignee.displayName,
	})
	// TRANSLATORS Confirmation. {title} is the title of the new Deck card, {user} the display name of the person it is assigned to, {board} the title of the board.
	target.showMessage(t('eurooffice', 'Task "{title}" assigned to {user} in "{board}"', { title, user: assignee.displayName, board: board.title }, undefined, PLAIN))
}

/**
 * Keep a file name from closing the markdown link it is the label of.
 *
 * @param {string} label the link text
 * @return {string} the label with brackets escaped
 */
function escapeMarkdownLabel(label) {
	return String(label).replace(/([\\[\]])/g, '\\$1')
}
