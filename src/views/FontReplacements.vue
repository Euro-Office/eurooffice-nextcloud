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

		<table v-if="rows.length > 0" class="font-replacements__table">
			<thead>
				<tr>
					<th>{{ t('eurooffice', 'Missing font') }}</th>
					<th>{{ t('eurooffice', 'Use instead') }}</th>
					<th>{{ t('eurooffice', 'Status') }}</th>
					<th><span class="hidden-visually">{{ t('eurooffice', 'Actions') }}</span></th>
				</tr>
			</thead>
			<tbody>
				<tr v-for="row in rows" :key="row.id">
					<td>
						<NcTextField
							v-model="row.font"
							label-outside
							:aria-label="t('eurooffice', 'Missing font')"
							:disabled="saving" />
					</td>
					<td>
						<NcTextField
							v-model="row.replacement"
							label-outside
							list="eurooffice-font-families"
							:aria-label="t('eurooffice', 'Use instead')"
							:disabled="saving" />
					</td>
					<td class="font-replacements__status">
						{{ statusText(row) }}
					</td>
					<td>
						<NcButton
							variant="tertiary"
							:aria-label="t('eurooffice', 'Remove the replacement for {name}', { name: row.font }, undefined, { escape: false })"
							:disabled="saving"
							@click="removeRow(row)">
							<template #icon>
								<span class="icon-delete" aria-hidden="true" />
							</template>
						</NcButton>
					</td>
				</tr>
			</tbody>
		</table>
		<datalist id="eurooffice-font-families">
			<option v-for="family in families" :key="family" :value="family" />
		</datalist>

		<NcNoteCard v-if="errorMessage" type="error" class="font-replacements__note">
			{{ errorMessage }}
			<NcButton v-if="conflict" @click="reload">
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
			<NcButton :disabled="saving" @click="addRow">
				<template #icon>
					<span class="icon-add" aria-hidden="true" />
				</template>
				{{ t('eurooffice', 'Add replacement') }}
			</NcButton>
			<NcButton variant="primary" :disabled="saving || !changed" @click="save">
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
import NcTextField from '@nextcloud/vue/components/NcTextField'

let nextId = 0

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

	components: { NcButton, NcNoteCard, NcTextField },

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
			families: [],
			saving: false,
			conflict: false,
			errorMessage: '',
		}
	},

	computed: {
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
			try {
				const { data } = await axios.get(generateUrl('/apps/eurooffice/ajax/fonts/replacements'))
				this.available = data.available !== false
				if (!this.available) return
				this.current = data.replacements ?? []
				this.needsRegeneration = Boolean(data.needsRegeneration)
				// Keep what the user is typing, with the revision it is based on
				if (!this.changed) this.edit(data)
			} catch (e) {
				this.available = true
				this.showError(t('eurooffice', 'Failed to load the font replacements: {error}', { error: this.errorOf(e) }, undefined, { escape: false }))
				return
			}
			try {
				const { data } = await axios.get(generateUrl('/apps/eurooffice/ajax/fonts/families'))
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
			this.rows.push({ id: nextId++, font: '', replacement: '' })
		},

		removeRow(row) {
			this.rows = this.rows.filter(({ id }) => id !== row.id)
		},

		reload() {
			this.clearError()
			this.rows = []
			this.original = []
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
			try {
				const { data } = await axios.put(generateUrl('/apps/eurooffice/ajax/fonts/replacements'), {
					revision: this.revision,
					replacements,
				})
				this.current = data.replacements
				this.needsRegeneration = data.needsRegeneration
				this.edit(data)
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

	&__table {
		width: 100%;
		max-width: 900px;

		th,
		td {
			padding: 4px 8px 4px 0;
			text-align: start;
			vertical-align: middle;
		}

		th {
			color: var(--color-text-maxcontrast);
		}
	}

	&__status {
		width: 220px;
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
