<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcDialog :name="dialogName"
		:buttons="buttons"
		size="small"
		is-form
		@update:open="$emit('close', null)">
		<div class="eurooffice-save-as">
			<NcTextField ref="name"
				v-model="input"
				:label="nameLabel"
				:error="!!error"
				:helper-text="error || hint"
				autocomplete="off"
				spellcheck="false" />
			<!-- The text under the field is not read out when it appears -->
			<span class="hidden-visually" role="status">{{ error || hint }}</span>
			<NcCheckboxRadioSwitch v-if="replaceable" v-model="replace">
				{{ replaceLabel }}
			</NcCheckboxRadioSwitch>
			<NcFormBoxButton :label="folderLabel"
				:description="folderText"
				:aria-label="folderLabel + ': ' + folderText"
				inverted-accent
				@click="chooseFolder">
				<template #icon>
					<NcIconSvgWrapper :path="folderIcon" inline />
				</template>
			</NcFormBoxButton>
		</div>
	</NcDialog>
</template>

<script>
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcFormBoxButton from '@nextcloud/vue/components/NcFormBoxButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { validateFilename } from '@nextcloud/files'
import { getClient, getDefaultPropfind, getRootPath, resultToNode } from '@nextcloud/files/dav'
import { t } from '@nextcloud/l10n'
import { canReplace, createNameCheck, getExtension, isOpenDocument, isPicked, pickTarget, toFileName } from '../saveAs.js'

// mdiFolderOpenOutline
const FOLDER_ICON = 'M6.1,10L4,18V8H21A2,2 0 0,0 19,6H12L10,4H4A2,2 0 0,0 2,6V18A2,2 0 0,0 4,20H19C19.9,20 20.7,19.4 20.9,18.5L23.2,10H6.1M19,18H6L7.6,12H20.6L19,18Z'

export default {
	name: 'SaveAsDialog',

	components: { NcCheckboxRadioSwitch, NcDialog, NcFormBoxButton, NcIconSvgWrapper, NcTextField },

	props: {
		fileName: {
			type: String,
			required: true,
		},
		folder: {
			type: String,
			required: true,
		},
		openFileId: {
			type: [String, Number],
			default: null,
		},
	},

	emits: ['close'],

	data() {
		return {
			input: this.fileName,
			dir: this.folder,
			// What already has the name in the folder
			existing: null,
			replace: false,
			// The name, id and path of the file that was picked, until the name or the folder changes
			picked: null,
			dialogName: t('eurooffice', 'Save as'),
			nameLabel: t('eurooffice', 'File name'),
			folderLabel: t('eurooffice', 'Folder or existing file'),
			folderIcon: FOLDER_ICON,
			replaceLabel: t('eurooffice', 'Replace the existing file'),
		}
	},

	computed: {
		name() {
			return toFileName(this.input, getExtension(this.fileName), this.picked?.name)
		},
		path() {
			return this.dir.replace(/\/+$/, '') + '/' + this.name
		},
		error() {
			if (!this.name) {
				return t('eurooffice', 'Enter a file name')
			}
			try {
				validateFilename(this.name)
				return ''
			} catch (error) {
				return t('eurooffice', '"{text}" is not allowed in a file name', { text: error.segment ?? this.name }, undefined, { escape: false, sanitize: false })
			}
		},
		replaceable() {
			return canReplace(this.existing, this.openFileId)
		},
		hint() {
			if (!this.existing || this.replace) {
				return ''
			}
			return isOpenDocument(this.existing, this.openFileId)
				? t('eurooffice', 'This is the open document, so it cannot be replaced. The copy will get a number after its name.')
				: t('eurooffice', 'This name is already in use in the folder. The copy will get a number after its name.')
		},
		folderText() {
			return this.dir === '/' ? t('eurooffice', 'All files') : this.dir
		},
		buttons() {
			return [
				{
					label: t('core', 'Cancel'),
					callback: () => this.$emit('close', null),
				},
				{
					label: t('eurooffice', 'Save'),
					type: 'submit',
					variant: 'primary',
					disabled: !!this.error,
					callback: () => this.save(),
				},
			]
		},
	},

	watch: {
		// Also when the name stays the same, for example after a space before it:
		// the field no longer shows the file that would be replaced
		input() {
			this.checkName()
		},
		path() {
			this.checkName()
		},
	},

	created() {
		this.nameCheck = createNameCheck(
			async (path) => {
				const result = await getClient().stat(getRootPath() + path, { details: true, data: getDefaultPropfind() })
				return resultToNode(result.data)
			},
			(existing, picked) => {
				this.existing = existing
				// Picking a file means replacing it, a typed name can be in use by accident
				this.replace = picked && this.replaceable
			},
		)
	},

	mounted() {
		this.checkName()
		// The dialog moves the focus into itself when it opens, so wait for that
		setTimeout(() => this.selectStem(), 100)
	},

	beforeUnmount() {
		this.nameCheck.stop()
	},

	methods: {
		/** Select the name without the extension, so it can be typed over */
		selectStem() {
			const field = this.$refs.name?.$el.querySelector('input')
			field?.focus()
			field?.setSelectionRange(0, this.input.length - getExtension(this.input).length)
		},
		/** Tell before saving when the copy will get another name */
		checkName() {
			if (!isPicked(this.picked, this.input, this.path)) {
				this.picked = null
			}
			// Both clear the checkbox: it is only ever for the file the user was told about
			if (this.error) {
				this.nameCheck.stop()
			} else {
				this.nameCheck.start(this.path, this.picked?.id)
			}
		},
		/** @return {Promise<boolean|undefined>} false to keep the dialog open */
		async save() {
			if (!await this.nameCheck.confirm()) {
				return false
			}
			this.$emit('close', { name: this.name, dir: this.dir, replaceId: this.replace ? this.existing.id : null })
		},
		chooseFolder() {
			pickTarget(
				t('eurooffice', 'Choose a folder or an existing file'),
				this.dir,
				getExtension(this.fileName),
				({ dir, name, id, path }) => {
					this.dir = dir
					this.input = name ?? this.input
					this.picked = name ? { name, id, path } : null
					// Also when the picked file already had the name in the field
					this.checkName()
				},
			)
		},
	},
}
</script>

<style scoped lang="scss">
.eurooffice-save-as {
	display: flex;
	flex-direction: column;
	row-gap: 12px;
	// The dialog cuts off what is outside, also the focus ring of the folder field
	padding: 8px 2px;
}

// The field breaks its helper text in the middle of words
.eurooffice-save-as :deep(.input-field__helper-text-message) {
	word-break: normal;
	overflow-wrap: anywhere;
}
</style>
