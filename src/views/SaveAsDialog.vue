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
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcFormBoxButton from '@nextcloud/vue/components/NcFormBoxButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { validateFilename } from '@nextcloud/files'
import { getClient, getRootPath } from '@nextcloud/files/dav'
import { t } from '@nextcloud/l10n'
import { createNameCheck, getExtension, toFileName } from '../saveAs.js'

// mdiFolderOpenOutline
const FOLDER_ICON = 'M6.1,10L4,18V8H21A2,2 0 0,0 19,6H12L10,4H4A2,2 0 0,0 2,6V18A2,2 0 0,0 4,20H19C19.9,20 20.7,19.4 20.9,18.5L23.2,10H6.1M19,18H6L7.6,12H20.6L19,18Z'

export default {
	name: 'SaveAsDialog',

	components: { NcDialog, NcFormBoxButton, NcIconSvgWrapper, NcTextField },

	props: {
		fileName: {
			type: String,
			required: true,
		},
		folder: {
			type: String,
			required: true,
		},
	},

	emits: ['close'],

	data() {
		return {
			input: this.fileName,
			dir: this.folder,
			nameTaken: false,
			dialogName: t('eurooffice', 'Save as'),
			nameLabel: t('eurooffice', 'File name'),
			folderLabel: t('eurooffice', 'Folder'),
			folderIcon: FOLDER_ICON,
		}
	},

	computed: {
		name() {
			return toFileName(this.input, getExtension(this.fileName))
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
		hint() {
			return this.nameTaken
				? t('eurooffice', 'This name is already in use in the folder. The copy will get a number after its name.')
				: ''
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
		path() {
			this.checkName()
		},
	},

	created() {
		this.nameCheck = createNameCheck(
			path => getClient().exists(getRootPath() + path),
			(taken) => { this.nameTaken = !!taken },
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
			if (this.error) {
				this.nameCheck.stop()
			} else {
				this.nameCheck.start(this.path)
			}
		},
		/** @return {Promise<boolean|undefined>} false to keep the dialog open */
		async save() {
			if (!await this.nameCheck.confirm()) {
				return false
			}
			this.$emit('close', { name: this.name, dir: this.dir })
		},
		chooseFolder() {
			OC.dialogs.filepicker(
				t('eurooffice', 'Choose folder'),
				(dir) => {
					this.dir = dir || '/'
				},
				false,
				'httpd/unix-directory',
				true,
				OC.dialogs.FILEPICKER_TYPE_CHOOSE,
				this.dir,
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
