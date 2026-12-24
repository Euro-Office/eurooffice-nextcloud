/**
 *
 * (c) Copyright Ascensio System SIA 2026
 *
 * This program is a free software product.
 * You can redistribute it and/or modify it under the terms of the GNU Affero General Public License
 * (AGPL) version 3 as published by the Free Software Foundation.
 * In accordance with Section 7(a) of the GNU AGPL its Section 15 shall be amended to the effect
 * that Ascensio System SIA expressly excludes the warranty of non-infringement of any third-party rights.
 *
 * This program is distributed WITHOUT ANY WARRANTY;
 * without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 * For details, see the GNU AGPL at: http://www.gnu.org/licenses/agpl-3.0.html
 *
 * The interactive user interfaces in modified source and object code versions of the Program
 * must display Appropriate Legal Notices, as required under Section 5 of the GNU AGPL version 3.
 *
 * All the Product's GUI elements, including illustrations and icon sets, as well as technical
 * writing content are licensed under the terms of the Creative Commons Attribution-ShareAlike 4.0 International.
 * See the License terms at http://creativecommons.org/licenses/by-sa/4.0/legalcode
 *
 */

/* global DocsAPI */

import moment from '@nextcloud/moment'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { describeRegistry, handleSmartPickerRequest, hasProviderRegistry, listProviders } from './smartpicker.js'
import { createUserActivityHandler } from './userActivity.js'

/**
 * @param {object} OCA Nextcloud OCA object
 */
(function(OCA) {

	OCA.Eurooffice = Object.assign({
		AppName: 'eurooffice',
		inframe: false,
		inviewer: false,
		fileId: null,
		shareToken: null,
		insertImageType: null,
	}, OCA.Eurooffice)

	OCA.Eurooffice.InitEditor = function() {

		const iframeEditor = document.getElementById('iframeEditor')
		if (!iframeEditor) {
			return
		}

		OCA.Eurooffice.fileId = iframeEditor.dataset.id
		OCA.Eurooffice.shareToken = iframeEditor.dataset.sharetoken
		OCA.Eurooffice.directToken = iframeEditor.dataset.directtoken
		OCA.Eurooffice.template = iframeEditor.dataset.template
		OCA.Eurooffice.inframe = !!iframeEditor.dataset.inframe
		OCA.Eurooffice.inviewer = !!iframeEditor.dataset.inviewer
		OCA.Eurooffice.filePath = iframeEditor.dataset.path
		OCA.Eurooffice.anchor = iframeEditor.getAttribute('data-anchor')
		OCA.Eurooffice.currentWindow = window
		OCA.Eurooffice.currentUser = OC.getCurrentUser()

		if (OCA.Eurooffice.inframe) {
			OCA.Eurooffice.currentWindow = window.parent
			OCA.Eurooffice.currentUser = OCA.Eurooffice.currentWindow.OC.getCurrentUser()
		}

		if (!OCA.Eurooffice.fileId && !OCA.Eurooffice.shareToken && !OCA.Eurooffice.directToken) {
			OCA.Eurooffice.showMessage(t(OCA.Eurooffice.AppName, 'FileId is empty'), 'error', { timeout: -1 })
			return
		}

		const configUrl = OCA.Eurooffice.getConfigUrl()

		axios.get(configUrl)
			.then((response) => {
				const config = response.data
				if (config) {
					OCA.Eurooffice.device = config.type
					if (OCA.Eurooffice.device === 'mobile') {
						OCA.Eurooffice.resizeEvents()
					}

					if (config.redirectUrl) {
						location.href = config.redirectUrl
						return
					}

					if (config.error != null) {
						OCA.Eurooffice.showMessage(config.error, 'error', { timeout: -1 })
						return
					}

					if (!config.documentServerUrl) {
						OCA.Eurooffice.showMessage('Nextcloud Office cannot be reached. Please contact admin', 'error', { timeout: -1 })
						return
					}

					const script = document.createElement('script')
					script.src = config.documentServerUrl + 'web-apps/apps/api/documents/api.js?shardKey=' + config.document.key
					script.setAttribute('nonce', btoa(OC.requestToken))
					script.onerror = function() {
						OCA.Eurooffice.showMessage(t(OCA.Eurooffice.AppName, 'Nextcloud Office cannot be reached. Please contact admin'), 'error', { timeout: -1 })
					}
					script.onload = function() {
						if (typeof DocsAPI === 'undefined') {
							OCA.Eurooffice.showMessage(t(OCA.Eurooffice.AppName, 'Nextcloud Office cannot be reached. Please contact admin'), 'error', { timeout: -1 })
							return
						}

						const docsVersion = DocsAPI.DocEditor.version().split('.')
						if ((docsVersion[0] < 6)
							|| (parseInt(docsVersion[0]) === 6 && parseInt(docsVersion[1]) === 0)) {
							OCA.Eurooffice.showMessage(t(OCA.Eurooffice.AppName, 'Not supported version'), 'error', { timeout: -1 })
							return
						}

						let docIsChanged = null
						let docIsChangedTimeout = null
						OCA.Eurooffice.documentTitle = config.document.title

						const showPageTitle = function() {
							OCA.Eurooffice.currentWindow.document.title = OCA.Eurooffice.documentTitle + (docIsChanged ? ' *' : '') + ' - ' + OC.theme.title
						}

						OCA.Eurooffice.setDocumentTitle = function(title) {
							OCA.Eurooffice.documentTitle = title
							showPageTitle()
						}

						const setPageTitle = function(event) {
							clearTimeout(docIsChangedTimeout)

							if (docIsChanged !== event.data) {
								const titleChange = function() {
									docIsChanged = event.data
									showPageTitle()
								}

								if (event === false || event.data) {
									titleChange()
								} else {
									docIsChangedTimeout = setTimeout(titleChange, 500)
								}
							}
						}
						setPageTitle(false)

						OCA.Eurooffice.documentType = config.documentType

						config.events = {
							onDocumentStateChange: setPageTitle,
							onDocumentReady: OCA.Eurooffice.onDocumentReady,
							onMakeActionLink: OCA.Eurooffice.onMakeActionLink,
						}

						config.events.onAppReady = function() {
							if (config.editorConfig.tenant) {
								OCA.Eurooffice.docEditor.showMessage(t(OCA.Eurooffice.AppName, 'You are using public demo Nextcloud Office server. Please do not store private sensitive data.'))
							}
							// Tell the editor whether the NC Assistant app is enabled.
							// The EditorController publishes this via initial state under
							// the 'eurooffice' namespace so it works on every editor layout
							// (including the inframe 'base' layout that doesn't run the
							// Assistant app's own initial-state bootstrap).
							//
							// Both features need a real Nextcloud user: the Reference and
							// TaskProcessing OCS routes are user-scoped, so on a public
							// share or an anonymous session they would only produce 401s.
							// Hide the affordances instead of offering something that fails.
							const hasUser = !!OCA.Eurooffice.currentUser?.uid && !OCA.Eurooffice.shareToken
							const assistantAvailable = hasUser
								&& !!OCP?.InitialState?.loadState?.('eurooffice', 'assistant-enabled', false)
							// Unlike the Assistant, the Smart Picker has no app or admin
							// switch to read: reference providers are part of Nextcloud
							// itself, so a logged-in user is the only condition. The typeof
							// guards keep older document servers working; the editor side of
							// these calls came with Euro-Office/web-apps#130.
							if (typeof OCA.Eurooffice.docEditor.setSmartPickerAvailable === 'function') {
								OCA.Eurooffice.docEditor.setSmartPickerAvailable(hasUser)
							}
							if (typeof OCA.Eurooffice.docEditor.setAssistantAvailable === 'function') {
								OCA.Eurooffice.docEditor.setAssistantAvailable(assistantAvailable)
							}
							// Give the editor the providers for its "/" menu. Embedded in
							// another page, the outer page serves every picker request
							// (see onRequestSmartPicker), so only its list can be opened and
							// listener.js pushes it on onDocumentReady. Push this page's own
							// list only when it is the top-level page.
							if (!(OCA.Eurooffice.inframe && window.parent !== window)) {
								OCA.Eurooffice.pushSmartPickerProviders('app-ready', hasUser)
							}
						}

						if ((OCA.Eurooffice.inframe && !OCA.Eurooffice.shareToken)
							|| (OCA.Eurooffice.currentUser.uid)) {
							config.events.onRequestSaveAs = OCA.Eurooffice.onRequestSaveAs
							config.events.onRequestInsertImage = OCA.Eurooffice.onRequestInsertImage
							config.events.onRequestMailMergeRecipients = OCA.Eurooffice.onRequestMailMergeRecipients
							config.events.onRequestCompareFile = OCA.Eurooffice.onRequestSelectDocument // todo: remove (for editors 7.4)
							config.events.onRequestSelectDocument = OCA.Eurooffice.onRequestSelectDocument
							config.events.onRequestSendNotify = OCA.Eurooffice.onRequestSendNotify
							config.events.onRequestReferenceData = OCA.Eurooffice.onRequestReferenceData
							config.events.onRequestOpen = OCA.Eurooffice.onRequestOpen
							config.events.onRequestReferenceSource = OCA.Eurooffice.onRequestReferenceSource
							config.events.onMetaChange = OCA.Eurooffice.onMetaChange
							config.events.onRequestRefreshFile = OCA.Eurooffice.onRequestRefreshFile
							config.events.onRequestSmartPicker = OCA.Eurooffice.onRequestSmartPicker

							if (OCA.Eurooffice.currentUser.uid) {
								config.events.onRequestUsers = OCA.Eurooffice.onRequestUsers
							}

							if (!OCA.Eurooffice.filePath) {
								OCA.Eurooffice.filePath = config._file_path
							}

							// Makes the title editable, so only when the server allows the rename
							if (config._canRename && OCA.Eurooffice.currentUser.uid && !OCA.Eurooffice.shareToken) {
								config.events.onRequestRename = OCA.Eurooffice.onRequestRename
							}

							if (!OCA.Eurooffice.template) {
								config.events.onRequestHistory = OCA.Eurooffice.onRequestHistory
								config.events.onRequestHistoryData = OCA.Eurooffice.onRequestHistoryData
								config.events.onRequestRestore = OCA.Eurooffice.onRequestRestore
								config.events.onRequestHistoryClose = OCA.Eurooffice.onRequestHistoryClose
							}
						}

						// A co-editor's rename changes the title on a share link too,
						// also for someone who isn't logged in
						if (OCA.Eurooffice.shareToken) {
							config.events.onMetaChange = OCA.Eurooffice.onMetaChange
						}

						if (OCA.Eurooffice.directEditor || OCA.Eurooffice.inframe) {
							config.events.onRequestClose = OCA.Eurooffice.onRequestClose
						}

						// Core skips idle tracking for guests, so there is nothing to report for them
						if (OCA.Eurooffice.currentUser?.uid) {
							const onUserActivity = createUserActivityHandler(OCA.Eurooffice.currentWindow)
							if (onUserActivity) {
								config.events.onUserActivity = onUserActivity
							}
						}

						if (OCA.Eurooffice.inframe
							&& config._files_sharing && !OCA.Eurooffice.shareToken
							&& window.parent.OCA.Eurooffice.context) {
							config.events.onRequestSharingSettings = OCA.Eurooffice.onRequestSharingSettings
						}

						OCA.Eurooffice.docEditor = new DocsAPI.DocEditor('iframeEditor', config)

						if (OCA.Eurooffice.directEditor) {
							OCA.Eurooffice.directEditor.loaded()
						}

						if (!OCA.Eurooffice.directEditor
							&& config.type === 'mobile') {
							const appIframe = document.querySelector('#app > iframe')
							if (appIframe && window.getComputedStyle(appIframe).position === 'fixed') {
								appIframe.style.height = 'calc(100% - 50px)'
							}
						}

						const favicon = OC.filePath(OCA.Eurooffice.AppName, 'img', OCA.Eurooffice.documentType + '.ico')
						if (OCA.Eurooffice.inframe) {
							window.parent.postMessage({
								method: 'changeFavicon',
								param: favicon,
							},
							'*')
						} else {
							const faviconLink = document.querySelector('link[rel="icon"]')
							if (faviconLink) {
								faviconLink.setAttribute('href', favicon)
							}
						}
					}
					document.head.appendChild(script)
				}
			})
			.catch((error) => {
				OCA.Eurooffice.showMessage(error.message || t(OCA.Eurooffice.AppName, 'Failed to load configuration'), 'error', { timeout: -1 })
			})
	}

	OCA.Eurooffice.onRequestHistory = function(version) {
		axios.get(OC.generateUrl('apps/' + OCA.Eurooffice.AppName + '/ajax/history?fileId={fileId}',
			{
				fileId: OCA.Eurooffice.fileId || 0,
			}))
			.then((response) => {
				OCA.Eurooffice.refreshHistory(response.data, version)
			})
	}

	OCA.Eurooffice.onRequestHistoryData = function(event) {
		const version = event.data

		axios.get(OC.generateUrl('apps/' + OCA.Eurooffice.AppName + '/ajax/version?fileId={fileId}&version={version}',
			{
				fileId: OCA.Eurooffice.fileId || 0,
				version,
			}))
			.then((response) => {
				let data = response.data
				if (data.error) {
					data = {
						error: data.error,
						version,
					}
				}
				OCA.Eurooffice.docEditor.setHistoryData(data)
			})
	}

	OCA.Eurooffice.onRequestRestore = function(event) {
		const version = event.data.version

		axios.put(OC.generateUrl('apps/' + OCA.Eurooffice.AppName + '/ajax/restore'), {
			fileId: OCA.Eurooffice.fileId || 0,
			version,
		})
			.then((response) => {
				const data = response.data
				OCA.Eurooffice.refreshHistory(data, data.at(-1).version)

				if (OCA.Eurooffice.inframe) {
					window.parent.postMessage({
						method: 'onRefreshVersionsDialog',
					},
					'*')
				}
			})
	}

	OCA.Eurooffice.onRequestHistoryClose = function() {
		location.reload(true)
	}

	OCA.Eurooffice.onDocumentReady = function() {
		OCA.Eurooffice.pushSmartPickerProviders('document-ready',
			!!OCA.Eurooffice.currentUser?.uid && !OCA.Eurooffice.shareToken)
		if (OCA.Eurooffice.inframe) {
			window.parent.postMessage({
				method: 'onDocumentReady',
				param: {},
			},
			'*')
		}

		OCA.Eurooffice.resize()
		OCA.Eurooffice.setViewport()
	}

	OCA.Eurooffice.onRequestSaveAs = function(event) {
		const saveData = {
			name: event.data.title,
			url: event.data.url,
		}

		if (OCA.Eurooffice.filePath) {
			const arrayPath = OCA.Eurooffice.filePath.split('/')
			arrayPath.pop()
			arrayPath.shift()
			saveData.dir = '/' + arrayPath.join('/')
		}

		if (OCA.Eurooffice.inframe) {
			window.parent.postMessage({
				method: 'editorRequestSaveAs',
				param: saveData,
			},
			'*')
		} else {
			OC.dialogs.filepicker(t(OCA.Eurooffice.AppName, 'Save as'),
				function(fileDir) {
					saveData.dir = fileDir
					OCA.Eurooffice.editorSaveAs(saveData)
				},
				false,
				'httpd/unix-directory',
				true,
				OC.dialogs.FILEPICKER_TYPE_CHOOSE,
				saveData.dir)
		}
	}

	OCA.Eurooffice.editorSaveAs = function(saveData) {
		axios.post(OC.generateUrl('apps/' + OCA.Eurooffice.AppName + '/ajax/save'), saveData)
			.then((response) => {
				const data = response.data
				if (data.error) {
					OCA.Eurooffice.showMessage(data.error, 'error')
					return
				}

				OCA.Eurooffice.showMessage(t(OCA.Eurooffice.AppName, 'File saved') + ' (' + data.name + ')')
			})
	}

	OCA.Eurooffice.onRequestInsertImage = function(event) {
		const imageMimes = [
			'image/bmp', 'image/x-bmp', 'image/x-bitmap', 'application/bmp',
			'image/gif', 'image/tiff',
			'image/jpeg', 'image/jpg', 'application/jpg', 'application/x-jpg',
			'image/png', 'image/x-png', 'application/png', 'application/x-png',
			'image/svg+xml',
		]

		if (event.data) {
			OCA.Eurooffice.insertImageType = event.data.c
		}

		if (OCA.Eurooffice.inframe) {
			window.parent.postMessage({
				method: 'editorRequestInsertImage',
				param: imageMimes,
			},
			'*')
		} else {
			OC.dialogs.filepicker(t(OCA.Eurooffice.AppName, 'Insert image'),
				OCA.Eurooffice.editorInsertImage,
				false,
				imageMimes,
				true)
		}
	}

	OCA.Eurooffice.editorInsertImage = function(filePath) {
		axios.get(OC.generateUrl('apps/' + OCA.Eurooffice.AppName + '/ajax/url?filePath={filePath}',
			{
				filePath,
			}))
			.then((response) => {
				const data = response.data
				if (data.error) {
					OCA.Eurooffice.showMessage(data.error, 'error')
					return
				}

				if (OCA.Eurooffice.insertImageType) {
					data.c = OCA.Eurooffice.insertImageType
				}

				OCA.Eurooffice.docEditor.insertImage(data)
			})
	}

	/**
	 * Send the editor the providers for its "/" menu.
	 *
	 * Called more than once on purpose. The provider list is server-rendered, but
	 * each app's picker component registers itself when its script runs, and only
	 * registered ones are openable -- so the answer can improve after app-ready.
	 * Pushing again later costs nothing and removes the race.
	 *
	 * @param {string} reason which moment triggered this, for logs
	 * @param {boolean} hasUser whether a Nextcloud user is present
	 */
	OCA.Eurooffice.pushSmartPickerProviders = function(reason, hasUser) {
		if (!hasUser || typeof OCA.Eurooffice.docEditor?.setSmartPickerProviders !== 'function') {
			return
		}
		if (!hasProviderRegistry()) {
			console.warn('[EO picker] no openable providers in this page at ' + reason,
				{ inframe: OCA.Eurooffice.inframe, ...describeRegistry() })
			return
		}
		OCA.Eurooffice.docEditor.setSmartPickerProviders({ providers: listProviders() })
	}

	OCA.Eurooffice.onRequestSmartPicker = function(event) {
		// The web-apps Gateway delivers the user's current selection via
		// event.data.selectedText so the NC Assistant can seed its input
		// with the text the user wants to operate on.
		const selectedText = event?.data?.selectedText ?? event?.selectedText ?? ''
		const source = event?.data?.source ?? event?.source ?? 'smartpicker'
		// When the editor presented the provider list itself it names the chosen
		// provider, so we open that provider's picker directly instead of the
		// Nextcloud provider-selection modal.
		const providerId = event?.data?.providerId ?? event?.providerId ?? ''
		// Only relay when there really is an outer page. When the editor is opened
		// standalone this page IS the top level, so window.parent is window and the
		// message would be posted straight back to ourselves -- it looked like the
		// picker silently doing nothing. Serve it here instead.
		if (OCA.Eurooffice.inframe && window.parent !== window) {
			window.parent.postMessage({
				method: 'editorRequestSmartPicker',
				param: { selectedText, source, providerId },
			}, '*')
			return
		}

		handleSmartPickerRequest({
			selectedText,
			source,
			providerId,
			target: {
				// Standalone means not in the Viewer, so no focus trap to join.
				isInsideViewer: () => false,
				insertLink: (link) => OCA.Eurooffice.docEditor?.insertLink(link),
				insertResult: (result) => OCA.Eurooffice.docEditor?.insertAssistantResult?.(result),
				cancel: () => {
					if (typeof OCA.Eurooffice.docEditor?.setSmartPickerCancel === 'function') {
						OCA.Eurooffice.docEditor.setSmartPickerCancel()
					}
				},
			},
		})
	}

	OCA.Eurooffice.onRequestMailMergeRecipients = function() {
		const recipientMimes = [
			'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		]

		if (OCA.Eurooffice.inframe) {
			window.parent.postMessage({
				method: 'editorRequestMailMergeRecipients',
				param: recipientMimes,
			},
			'*')
		} else {
			OC.dialogs.filepicker(t(OCA.Eurooffice.AppName, 'Select recipients'),
				OCA.Eurooffice.editorSetRecipient,
				false,
				recipientMimes,
				true)
		}
	}

	OCA.Eurooffice.editorSetRecipient = function(filePath) {
		axios.get(OC.generateUrl('apps/' + OCA.Eurooffice.AppName + '/ajax/url?filePath={filePath}',
			{
				filePath,
			}))
			.then((response) => {
				const data = response.data
				if (data.error) {
					OCA.Eurooffice.showMessage(data.error, 'error')
					return
				}

				OCA.Eurooffice.docEditor.setMailMergeRecipients(data)
			})
	}

	OCA.Eurooffice.editorReferenceSource = function(filePath) {
		if (filePath === OCA.Eurooffice.filePath) {
			OCA.Eurooffice.showMessage(t(OCA.Eurooffice.AppName, 'The data source must not be the current document'), 'error')
			return
		}

		axios.post(OC.generateUrl('apps/' + OCA.Eurooffice.AppName + '/ajax/reference'), {
			path: filePath,
		})
			.then((response) => {
				const data = response.data
				if (data.error) {
					OCA.Eurooffice.showMessage(data.error, 'error')
					return
				}
				OCA.Eurooffice.docEditor.setReferenceSource(data)
			})
	}

	OCA.Eurooffice.onRequestClose = function() {
		if (OCA.Eurooffice.directEditor) {
			OCA.Eurooffice.directEditor.close()
			return
		}

		OCA.Eurooffice.docEditor.destroyEditor()

		window.parent.postMessage({
			method: 'editorRequestClose',
		},
		'*')
	}

	OCA.Eurooffice.onRequestSharingSettings = function() {
		window.parent.postMessage({
			method: 'editorRequestSharingSettings',
		},
		'*')
	}

	OCA.Eurooffice.onRequestSelectDocument = function(event) {
		const revisedMimes = [
			'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		]

		if (OCA.Eurooffice.inframe) {
			window.parent.postMessage({
				method: 'editorRequestSelectDocument',
				param: revisedMimes,
				documentSelectionType: event.data.c,
			},
			'*')
		} else {
			let title
			switch (event.data.c) {
			case 'combine':
				title = t(OCA.Eurooffice.AppName, 'Select file to combine')
				break
			case 'compare':
				title = t(OCA.Eurooffice.AppName, 'Select file to compare')
				break
			case 'insert-text':
				title = t(OCA.Eurooffice.AppName, 'Select file to insert text')
				break
			default:
				title = t(OCA.Eurooffice.AppName, 'Select file')
			}
			OC.dialogs.filepicker(title,
				OCA.Eurooffice.editorSetRequested.bind({ documentSelectionType: event.data.c }),
				false,
				revisedMimes,
				true)
		}
	}

	OCA.Eurooffice.editorSetRequested = function(filePath) {
		const documentSelectionType = this.documentSelectionType
		axios.get(OC.generateUrl('apps/' + OCA.Eurooffice.AppName + '/ajax/url?filePath={filePath}',
			{
				filePath,
			}))
			.then((response) => {
				const data = response.data
				if (data.error) {
					OCP.Toast.error(data.error)
					return
				}
				data.c = documentSelectionType

				OCA.Eurooffice.docEditor.setRequestedDocument(data)
			})
	}

	OCA.Eurooffice.onMakeActionLink = function(event) {
		let url = location.href
		if (event && event.data) {
			const indexAnchor = url.indexOf('#')
			if (parseInt(indexAnchor) !== -1) {
				url = url.substring(0, indexAnchor)
			}

			let data = JSON.stringify(event.data)
			data = 'anchor=' + encodeURIComponent(data)

			const inframeRegex = /inframe=([^&]*&?)/g
			if (inframeRegex.test(url)) {
				url = url.replace(inframeRegex, data)
			}

			const anchorRegex = /anchor=([^&]*)/g
			if (anchorRegex.test(url)) {
				url = url.replace(anchorRegex, data)
			} else {
				url += (url.indexOf('?') === -1) ? '?' : '&'
				url += data
			}
		}

		OCA.Eurooffice.docEditor.setActionLink(url)
	}

	OCA.Eurooffice.onRequestUsers = function(event) {
		const operationType = typeof (event.data.c) !== 'undefined' ? event.data.c : null
		switch (operationType) {
		case 'info': {
			axios.get(OC.generateUrl('apps/' + OCA.Eurooffice.AppName + '/ajax/userInfo?userIds={userIds}',
				{
					userIds: JSON.stringify(event.data.id),
				}))
				.then((response) => {
					OCA.Eurooffice.docEditor.setUsers({
						c: operationType,
						users: response.data,
					})
				})
			break
		}
		default: {
			let requestString = 'apps/' + OCA.Eurooffice.AppName + '/ajax/users?fileId={fileId}&operationType=' + operationType
			if (typeof (event.data.search) !== 'undefined') {
				requestString += '&from=' + event.data.from + '&count=' + event.data.count + '&search=' + encodeURIComponent(event.data.search)
			}
			axios.get(OC.generateUrl(requestString,
				{
					fileId: OCA.Eurooffice.fileId || 0,
				}))
				.then((response) => {
					OCA.Eurooffice.docEditor.setUsers({
						c: operationType,
						users: response.data,
						// support v9.0
						total: 1 + (!event.data.count || response.data.length < event.data.count ? 0 : (event.data.from + event.data.count)),
						// since v9.0.1
						isPaginated: true,
					})
				})
		}
		}
	}

	OCA.Eurooffice.onRequestSendNotify = function(event) {
		const actionLink = event.data.actionLink
		const comment = event.data.message
		const emails = event.data.emails

		const fileId = OCA.Eurooffice.fileId

		axios.post(OC.generateUrl('apps/' + OCA.Eurooffice.AppName + '/ajax/mention'), {
			fileId,
			anchor: JSON.stringify(actionLink),
			comment,
			emails,
		})
			.then((response) => {
				const data = response.data
				if (data.error) {
					OCA.Eurooffice.showMessage(data.error, 'error')
					return
				}

				OCA.Eurooffice.showMessage(data.message)
			})
	}

	OCA.Eurooffice.onRequestReferenceData = function(event) {
		const link = event.data.link
		const referenceData = event.data.referenceData
		const path = event.data.path

		axios.post(OC.generateUrl('apps/' + OCA.Eurooffice.AppName + '/ajax/reference'), {
			referenceData,
			path,
			link,
		})
			.then((response) => {
				const data = response.data
				if (data.error) {
					OCA.Eurooffice.showMessage(data.error, 'error')
					return
				}

				OCA.Eurooffice.docEditor.setReferenceData(data)
			})
	}

	OCA.Eurooffice.onRequestOpen = function(event) {
		const filePath = event.data.path
		const fileId = event.data.referenceData.fileKey
		const windowName = event.data.windowName
		const sourceUrl = OC.generateUrl(`apps/${OCA.Eurooffice.AppName}/${fileId}?filePath=${OC.encodePath(filePath)}`)
		window.open(sourceUrl, windowName)
	}

	OCA.Eurooffice.onRequestReferenceSource = function(event) {
		const referenceSourceMimes = [
			'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		]
		if (OCA.Eurooffice.inframe) {
			window.parent.postMessage({
				method: 'editorRequestReferenceSource',
				param: referenceSourceMimes,
			},
			'*')
		} else {
			OC.dialogs.filepicker(t(OCA.Eurooffice.AppName, 'Select data source'),
				OCA.Eurooffice.editorReferenceSource,
				false,
				referenceSourceMimes,
				true)
		}
	}

	// The answers to the rename and path requests can arrive out of order. Only
	// the answer to the latest request sets the path.
	let pathRequest = 0
	let renamesPending = 0
	// The last title the editors were sent while the user's own renames were
	// pending, and the name in the answer that set the path and whether the
	// editors were sent that name
	let titleDuringRename
	let renamedTo
	let renamedTitleSent

	/**
	 * @param {string} message a message, whose last sentence may have no full stop
	 * @param {string} sentence the sentence to add
	 */
	const addSentence = function(message, sentence) {
		return message + (/[.!?…。！？]$/.test(message) ? ' ' : '. ') + sentence
	}

	OCA.Eurooffice.onRequestRename = function(event) {
		const request = ++pathRequest
		renamesPending++
		axios.post(generateUrl('/apps/' + OCA.Eurooffice.AppName + '/ajax/rename'), {
			fileId: OCA.Eurooffice.fileId,
			filePath: OCA.Eurooffice.filePath || '',
			name: event.data,
		})
			.then((response) => {
				const data = response.data
				if (request === pathRequest) {
					OCA.Eurooffice.setDocumentTitle(data.name)
					OCA.Eurooffice.setFilePath(data.path)
					renamedTo = data.name
					renamedTitleSent = data.titleSent
				}

				let message = data.message || ''
				if (!data.titleSent) {
					const reload = t(OCA.Eurooffice.AppName, 'Reload the page to see the current name.')
					message = message ? addSentence(message, reload) : reload
				}
				if (message) {
					OCA.Eurooffice.showMessage(message)
				}
			})
			.catch((error) => {
				const status = error.response?.status
				const data = error.response?.data || {}
				let message
				if (status === 429) {
					// The rate limit of the endpoint
					message = t(OCA.Eurooffice.AppName, 'Too many renames in a short time. Wait a minute, then reload the page and try again.')
				} else if (status === 401 || status === 412) {
					// Not logged in any more, or the CSRF check failed again after
					// @nextcloud/axios fetched a new request token
					message = t(OCA.Eurooffice.AppName, 'Your session has expired. Reload the page and try again.')
				} else {
					message = data.error || t(OCA.Eurooffice.AppName, 'The file could not be renamed')
					// Unless the server sent the editors the file's name, the editor
					// still shows the typed one
					if (!data.titleSent) {
						message = addSentence(message, t(OCA.Eurooffice.AppName, 'Reload the page to see the current name.'))
					}
				}
				OCA.Eurooffice.showMessage(message, 'error')
			})
			.finally(() => {
				renamesPending--
				if (renamesPending) {
					return
				}

				// A title other than the name in the answer can be from a co-editor's
				// rename after this one. The answer replaced it, or after an error
				// gave no path for it. When the editors were not sent the answer's
				// name, the title can also be from a rename before this one: the
				// answer's name stays, and the message asks for a reload.
				const title = titleDuringRename
				titleDuringRename = undefined
				if (title !== undefined && title !== renamedTo && (renamedTo === undefined || renamedTitleSent)) {
					OCA.Eurooffice.setDocumentTitle(title)
					OCA.Eurooffice.refreshFilePath()
				}
				renamedTo = undefined
				renamedTitleSent = undefined
			})
	}

	/**
	 * Ask the server for the file's path in this user's folder, which a co-editor's
	 * rename can change
	 */
	OCA.Eurooffice.refreshFilePath = function() {
		const request = ++pathRequest
		axios.get(generateUrl('/apps/' + OCA.Eurooffice.AppName + '/ajax/path'), {
			params: {
				fileId: OCA.Eurooffice.fileId,
				filePath: OCA.Eurooffice.filePath,
			},
		})
			.then((response) => {
				if (request === pathRequest) {
					OCA.Eurooffice.setFilePath(response.data.path)
				}
			})
			.catch((error) => {
				console.warn('Eurooffice: could not get the path of the renamed file', error)
			})
	}

	/**
	 * Keep what depends on the file's path in step after a rename
	 *
	 * @param {string} path the file's path in the user's folder
	 */
	OCA.Eurooffice.setFilePath = function(path) {
		const oldPath = OCA.Eurooffice.filePath
		if (!path || !oldPath || path === oldPath) {
			return
		}
		OCA.Eurooffice.filePath = path

		// A reload of this page has to find the file by its new path too
		const url = new URL(window.location.href)
		if (url.searchParams.has('filePath')) {
			url.searchParams.set('filePath', path)
			window.history.replaceState(window.history.state, '', url)
		}

		if (OCA.Eurooffice.inframe) {
			window.parent.postMessage({
				method: 'editorRenamed',
				param: { oldPath, path },
			},
			'*')
		}
	}

	OCA.Eurooffice.onMetaChange = function(event) {
		// Sent to every editor of the document when someone renames the file
		if (event.data.title !== undefined && event.data.title !== OCA.Eurooffice.documentTitle) {
			OCA.Eurooffice.setDocumentTitle(event.data.title)

			// The file has a new path for this user if it was renamed in a folder
			// they share, but not if it is the root of a share they received, which
			// keeps their own name. Ask the server. After this user's own rename,
			// the answer to the rename request has the new path, and the title is
			// checked against it when the request ends.
			if (renamesPending) {
				titleDuringRename = event.data.title
			} else if (OCA.Eurooffice.filePath && !OCA.Eurooffice.shareToken) {
				OCA.Eurooffice.refreshFilePath()
			}
		}

		if (event.data.favorite !== undefined) {
			axios.post(OC.generateUrl('apps/files/api/v1/files' + OC.encodePath(OCA.Eurooffice.filePath)), {
				tags: event.data.favorite ? [OC.TAG_FAVORITE] : [],
			})
				.then(() => {
					OCA.Eurooffice.docEditor.setFavorite(event.data.favorite)
				})
		}
	}

	OCA.Eurooffice.onRequestRefreshFile = function() {
		const configUrl = OCA.Eurooffice.getConfigUrl()
		axios.get(configUrl)
			.then((response) => {
				OCA.Eurooffice.docEditor.refreshFile(response.data)
			})
	}

	OCA.Eurooffice.showMessage = function(message, type = 'success', props = null) {
		if (OCA.Eurooffice.directEditor) {
			OCA.Eurooffice.directEditor.loaded()
		}

		if (OCA.Eurooffice.inframe) {
			window.parent.postMessage({
				method: 'onShowMessage',
				param: {
					message,
					type,
					props,
				},
			},
			'*')
			return
		}

		switch (type) {
		case 'success':
			OCP.Toast.success(message, props)
			break
		case 'error':
			OCP.Toast.error(message, props)
			break
		}
	}

	OCA.Eurooffice.refreshHistory = function(response, version) {
		let data = {}
		if (response.error) {
			data = { error: response.error }
		} else {
			let currentVersion = 0
			response.forEach((fileVersion, i) => {
				if (fileVersion.version >= currentVersion) {
					currentVersion = fileVersion.version
				}

				fileVersion.created = moment(fileVersion.created * 1000).format('L LTS')
				if (fileVersion.changes) {
					fileVersion.changes.forEach((change, j) => {
						change.created = moment(change.created + '+00:00').format('L LTS')
					})
				}
			})

			if (version) {
				currentVersion = Math.min(currentVersion, version)
			}

			data = {
				currentVersion,
				history: response,
			}
		}
		OCA.Eurooffice.docEditor.refreshHistory(data)
	}

	OCA.Eurooffice.resize = function() {
		if (OCA.Eurooffice.device !== 'mobile') {
			return
		}

		const header = document.getElementById('header')
		const headerHeight = header ? header.offsetHeight : 50
		const wrapEl = document.querySelector('#app>iframe')
		if (wrapEl) {
			wrapEl.style.height = (screen.availHeight - headerHeight) + 'px'
			window.scrollTo(0, -1)
			wrapEl.style.height = (window.top.innerHeight - headerHeight) + 'px'
		}
	}

	OCA.Eurooffice.resizeEvents = function() {
		if (window.addEventListener) {
			if (/Android/i.test(navigator.userAgent)) {
				window.addEventListener('resize', OCA.Eurooffice.resize)
			}
			if (/iPhone|iPad|iPod/i.test(navigator.userAgent)) {
				window.addEventListener('orientationchange', OCA.Eurooffice.resize)
			}
		}
	}

	OCA.Eurooffice.setViewport = function() {
		document.querySelector('meta[name="viewport"]').setAttribute('content', 'width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=0')
	}

	OCA.Eurooffice.getConfigUrl = function() {
		const guestName = localStorage.getItem('nick')
		let configUrl = OC.linkToOCS('apps/' + OCA.Eurooffice.AppName + '/api/v1/config', 2) + (OCA.Eurooffice.fileId || 0)

		const params = []
		if (OCA.Eurooffice.filePath) {
			params.push('filePath=' + encodeURIComponent(OCA.Eurooffice.filePath))
		}
		if (OCA.Eurooffice.shareToken) {
			params.push('shareToken=' + encodeURIComponent(OCA.Eurooffice.shareToken))
		}
		if (OCA.Eurooffice.directToken) {
			document.documentElement.classList.add('eurooffice-full-page')
			params.push('directToken=' + encodeURIComponent(OCA.Eurooffice.directToken))
		}
		if (OCA.Eurooffice.template) {
			params.push('template=true')
		}
		if (guestName && guestName !== 'null') {
			params.push('guestName=' + encodeURIComponent(guestName))
		}
		if (OCA.Eurooffice.anchor) {
			params.push('anchor=' + encodeURIComponent(OCA.Eurooffice.anchor))
		}

		if (OCA.Eurooffice.inframe || OCA.Eurooffice.directToken) {
			params.push('inframe=true')
		}

		if (OCA.Eurooffice.inviewer) {
			params.push('inviewer=true')
		}

		if (OCA.Eurooffice.Desktop) {
			params.push('desktop=true')
		}
		if (params.length) {
			configUrl += '?' + params.join('&')
		}

		return configUrl
	}

	OCA.Eurooffice.InitEditor()

})(OCA)
