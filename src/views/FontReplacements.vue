<!--
   SPDX-FileCopyrightText: 2026 Euro-Office contributors
   SPDX-License-Identifier: AGPL-3.0-only
-->
<template>
	<div v-if="available" class="font-replacements">
		<h3>{{ t('eurooffice', 'Font replacements') }}</h3>
		<p class="settings-hint">
			{{ t('eurooffice', 'Choose which installed font to use when a document asks for a font that is not installed. The document itself is not changed.') }}
		</p>

		<div v-if="rows.length > 0" class="font-replacements__scroll">
			<table class="font-replacements__table">
				<thead>
					<tr>
						<th>{{ t('eurooffice', 'Missing font') }}</th>
						<th>{{ t('eurooffice', 'Use instead') }}</th>
						<th>{{ t('eurooffice', 'Status') }}</th>
						<th><span class="hidden-visually">{{ t('eurooffice', 'Actions') }}</span></th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="row in rows" :key="row.id" :data-id="row.id">
						<td>
							<NcTextField v-model="row.font"
								label-outside
								:aria-label="t('eurooffice', 'Missing font')"
								:disabled="locked" />
						</td>
						<td>
							<NcSelect v-model="row.replacement"
								:options="familiesFor(row)"
								:filter-by="isMatch"
								:clearable="false"
								:aria-label-combobox="t('eurooffice', 'Use instead')"
								:placeholder="t('eurooffice', 'Choose or type a font')"
								:disabled="locked"
								@search="row.search = $event">
								<template #selected-option="{ label }">
									<span class="font-replacements__name">{{ label }}</span>
								</template>
							</NcSelect>
						</td>
						<td class="font-replacements__status">
							{{ statusText(row) }}
						</td>
						<td>
							<NcButton variant="tertiary"
								:aria-label="t('eurooffice', 'Remove the replacement for {name}', { name: row.font }, undefined, { escape: false })"
								:disabled="locked"
								@click="removeRow(row)">
								<template #icon>
									<span class="icon-delete" aria-hidden="true" />
								</template>
							</NcButton>
						</td>
					</tr>
				</tbody>
			</table>
		</div>

		<NcNoteCard v-if="loadError || errorMessage" type="error" class="font-replacements__note">
			{{ loadError || errorMessage }}
			<NcButton v-if="conflict" :disabled="locked" @click="reload">
				{{ t('eurooffice', 'Discard my changes and load the list again') }}
			</NcButton>
		</NcNoteCard>
		<NcNoteCard v-else-if="needsRegeneration && !regenerating" type="info" class="font-replacements__note">
			{{ t('eurooffice', 'The saved font replacements take effect after the next regeneration.') }}
			<NcButton @click="$emit('regenerate')">
				{{ t('eurooffice', 'Regenerate') }}
			</NcButton>
		</NcNoteCard>

		<div class="font-replacements__actions">
			<NcButton :disabled="locked || !revision" @click="addRow()">
				<template #icon>
					<span class="icon-add" aria-hidden="true" />
				</template>
				{{ t('eurooffice', 'Add replacement') }}
			</NcButton>
			<NcButton variant="primary" :disabled="locked || !changed" @click="save">
				{{ t('eurooffice', 'Save') }}
			</NcButton>
		</div>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'

// The rows can be locked until the list is loaded. The controller gives up after 30 seconds.
const LOAD_TIMEOUT_MS = 45000

let nextId = 0

/**
 * Two names are the same font if only the case of Latin letters, spaces, dashes and commas differ, like on the
 * document server.
 *
 * @param {string} name the name of a font
 */
function getKey(name) {
	return name.replace(/[-, ]/g, '').replace(/[A-Z\u00C0-\u012F\u0131-\u017F]/g, (letter) => letter.toLowerCase())
}

/**
 * The list as it is sent to the document server: trimmed and without empty rows.
 *
 * @param {Array<{font: string, replacement: string}>} rows the rows
 */
function toList(rows) {
	return rows
		.map(({ font, replacement }) => ({ font: font.trim(), replacement: replacement.trim() }))
		.filter(({ font, replacement }) => font || replacement)
}

export default {
	name: 'FontReplacements',

	components: { NcButton, NcNoteCard, NcSelect, NcTextField },

	props: {
		/** Whether the document server is regenerating its fonts */
		regenerating: {
			type: Boolean,
			default: false,
		},
	},

	emits: ['regenerate'],

	data() {
		return {
			// Hidden until loaded: older document servers have no font replacements
			available: false,
			rows: [],
			// The list the rows started from, and its revision
			original: [],
			revision: '',
			// The list on the document server with the status of each line
			current: [],
			needsRegeneration: false,
			// How often the list was asked for and saved: an answer that was asked for before the last
			// time is outdated
			loads: 0,
			saves: 0,
			// Whether the user chose to replace the rows with the list that is being loaded
			discarding: false,
			families: [],
			saving: false,
			conflict: false,
			errorMessage: '',
			// Apart from the other errors: it is over once the list was loaded
			loadError: '',
		}
	},

	computed: {
		/** Nothing can be typed that the answer would replace */
		locked() {
			return this.saving || this.discarding
		},

		changed() {
			return JSON.stringify(toList(this.rows)) !== JSON.stringify(this.original)
		},
	},

	watch: {
		regenerating(running) {
			if (!running) this.load()
		},
	},

	mounted() {
		this.load()
	},

	methods: {
		t,

		async load() {
			const load = ++this.loads
			const saves = this.saves
			try {
				const { data } = await axios.get(generateUrl('/apps/eurooffice/ajax/fonts/replacements'), { timeout: LOAD_TIMEOUT_MS })
				if (load !== this.loads) return
				const discard = this.discarding
				this.discarding = false
				if (data.available === false) {
					// A document server that had the list is only out of reach for a moment:
					// the list stays, with what was typed in it
					if (this.revision) throw new Error(t('eurooffice', 'Custom font management requires the AdminPanel service to be enabled on the document server.'))
					this.available = false
					return
				}
				this.available = true
				if (saves === this.saves) {
					this.current = data.replacements ?? []
					this.needsRegeneration = Boolean(data.needsRegeneration)
					// Keep what the user is typing, with the revision it is based on. The rows of the same
					// list stay too: an empty row or a search is not a change yet
					if (discard || (!this.changed && data.revision !== this.revision)) this.edit(data)
				}
				this.loadError = ''
				// until then, the button to load the list again stays
				if (discard) this.clearError()
			} catch (e) {
				if (load !== this.loads) return
				this.discarding = false
				this.available = true
				// the list was saved since, and that answer is newer
				if (saves !== this.saves) return
				this.loadError = t('eurooffice', 'Failed to load the font replacements: {error}', { error: this.errorOf(e) }, undefined, { escape: false })
				return
			}
			try {
				const { data } = await axios.get(generateUrl('/apps/eurooffice/ajax/fonts/families'))
				if (load !== this.loads) return
				this.families = data.families ?? []
			} catch {
				// only suggestions, any name can be typed
			}
		},

		edit({ revision, replacements }) {
			this.revision = revision
			this.original = toList(replacements ?? [])
			this.rows = this.original.map((item) => ({ ...item, id: nextId++ }))
		},

		addRow() {
			const id = nextId++
			this.rows.push({ id, font: '', replacement: '' })
			// a new row may be far above the button
			this.$nextTick(() => this.$el.querySelector(`[data-id="${id}"] input`).focus())
		},

		isMatch(family, label, search) {
			// wider than the same font: the case of all letters
			return getKey(family).toLowerCase().includes(getKey(search).toLowerCase())
		},

		familiesFor({ search }) {
			// A font that was just uploaded is not known yet, so any name can be typed. It comes
			// last: Enter takes the first match.
			const name = search?.trim()
			return !name || this.families.some((family) => getKey(family) === getKey(name)) ? this.families : [...this.families, name]
		},

		removeRow(row) {
			this.rows = this.rows.filter(({ id }) => id !== row.id)
		},

		reload() {
			this.discarding = true
			this.load()
		},

		async save() {
			this.clearError()
			const replacements = toList(this.rows)
			if (replacements.some(({ font, replacement }) => !font || !replacement)) {
				this.showError(t('eurooffice', 'Enter both the missing font and the font to use instead.'))
				return
			}
			this.saving = true
			const loads = this.loads
			try {
				const { data } = await axios.put(generateUrl('/apps/eurooffice/ajax/fonts/replacements'), {
					revision: this.revision,
					replacements,
				})
				this.saves++
				this.loadError = ''
				this.current = data.replacements
				this.needsRegeneration = data.needsRegeneration
				this.edit(data)
				// a regeneration ended while saving, and this answer may have the status from before
				if (loads !== this.loads) this.load()
			} catch (e) {
				this.conflict = e.response?.status === 409
				if (this.conflict) {
					this.showError(t('eurooffice', 'The font replacements were changed somewhere else in the meantime. Your changes were not saved.'))
				} else if (e.response?.data?.code === 'not-writable') {
					this.showError(t('eurooffice', 'The document server cannot change the file with the font replacements. Your changes were not saved.'))
				} else {
					this.showError(t('eurooffice', 'Saving the font replacements failed: {error}', { error: this.errorOf(e) }, undefined, { escape: false }))
				}
			} finally {
				this.saving = false
			}
		},

		statusText(row) {
			const [item] = toList([row])
			const saved = item && this.current.find(({ font, replacement }) => font === item.font && replacement === item.replacement)
			switch (saved?.status) {
			case 'active':
				// The files are written before the services have restarted
				return this.regenerating ? t('eurooffice', 'Regenerating…') : t('eurooffice', 'Active')
			case 'pending':
				return this.regenerating ? t('eurooffice', 'Regenerating…') : t('eurooffice', 'Not applied yet')
			case 'replacement-missing':
				return t('eurooffice', 'Replacement not installed')
			case 'font-installed':
				return t('eurooffice', 'Not needed, the font is installed')
			case 'not-supported':
				return t('eurooffice', 'Not possible for symbol fonts')
			default:
				return item ? t('eurooffice', 'Not saved') : ''
			}
		},

		errorOf(e) {
			return e.response?.data?.error || e.message
		},

		showError(message) {
			this.errorMessage = message
		},

		clearError() {
			this.errorMessage = ''
			this.loadError = ''
			this.conflict = false
		},
	},
}
</script>

<style scoped lang="scss">
.font-replacements {
	display: flex;
	flex-direction: column;
	gap: 12px;
	margin-top: 24px;

	h3,
	.settings-hint {
		margin: 0;
	}

	h3 {
		font-size: 1.1em;
		font-weight: bold;
	}

	&__scroll {
		overflow-x: auto;
	}

	&__table {
		width: 100%;
		min-width: 560px;
		max-width: 900px;
		table-layout: fixed;

		th:nth-child(1) {
			width: 30%;
		}

		th:nth-child(2) {
			width: 35%;
		}

		th:nth-child(4) {
			width: 100px;
		}

		th,
		td {
			padding: 4px 8px 4px 0;
			text-align: start;
			vertical-align: middle;
		}

		th {
			color: var(--color-text-maxcontrast);
		}

		.v-select {
			width: 100%;
			min-width: 0;
			margin: 0;

			:deep(.vs__selected) {
				min-width: 0;
				max-width: 100%;
			}

			// the search field takes no room from the chosen font while the list is closed
			&:not(.vs--open) :deep(.vs__selected ~ .vs__search) {
				position: absolute;
				width: 0;
				padding: 0;
			}
		}
	}

	&__name {
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}

	&__note {
		margin: 0;
	}

	&__actions {
		display: flex;
		gap: 8px;
		flex-wrap: wrap;
	}
}
</style>
