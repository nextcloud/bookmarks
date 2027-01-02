<!--
  - Copyright (c) 2020-2024. The Nextcloud Bookmarks contributors.
  -
  - This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
  -->

<template>
	<NcAppNavigation class="navigation" :aria-label="t('bookmarks', 'Bookmarks')">
		<template #list>
			<NcAppNavigationItem key="menu-home"
				:to="{ name: routes.HOME }"
				:name="t('bookmarks', 'All bookmarks')">
				<template #icon>
					<HomeIcon :size="20" />
				</template>
				<template #counter>
					<NcCounterBubble :count="allBookmarksCount ?? 0" />
				</template>
			</NcAppNavigationItem>
			<NcAppNavigationItem key="menu-recent"
				:to="{ name: routes.RECENT }"
				:name="t('bookmarks', 'Recent')">
				<template #icon>
					<HistoryIcon :size="20" />
				</template>
			</NcAppNavigationItem>
			<NcAppNavigationItem key="menu-frequent"
				:to="{ name: routes.FREQUENT }"
				:name="t('bookmarks', 'Frequently clicked')">
				<template #icon>
					<Hotness :size="20" />
				</template>
			</NcAppNavigationItem>
			<NcAppNavigationItem key="menu-shared-folders"
				:to="{ name: routes.SHARED_FOLDERS }"
				:name="t('bookmarks', 'Shared with you')">
				<template #icon>
					<ShareVariantIcon :size="20" />
				</template>
				<template #counter>
					<NcCounterBubble :count="sharedFoldersCount ?? 0" />
				</template>
			</NcAppNavigationItem>
			<NcAppNavigationItem v-if="scrapingEnabled && archiveEnabled"
				key="menu-archived"
				:to="{ name: routes.ARCHIVED }"
				:name="t('bookmarks', 'Files')">
				<template #icon>
					<FileDocumentMultipleIcon :size="20" />
				</template>
				<template #counter>
					<NcCounterBubble :count="archivedBookmarksCount ?? 0" />
				</template>
			</NcAppNavigationItem>
			<NcAppNavigationItem key="menu-duplicated"
				:to="{ name: routes.DUPLICATED }"
				:name="t('bookmarks', 'Duplicates')">
				<template #icon>
					<VectorLinkIcon :size="20" />
				</template>
				<template #counter>
					<NcCounterBubble :count="duplicatedBookmarksCount ?? 0" />
				</template>
			</NcAppNavigationItem>
			<NcAppNavigationItem key="menu-unavailable"
				:to="{ name: routes.UNAVAILABLE }"
				:name="t('bookmarks', 'Broken links')">
				<template #icon>
					<LinkVariantOffIcon :size="20" />
				</template>
				<template #counter>
					<NcCounterBubble :count="unavailableBookmarksCount ?? 0" />
				</template>
			</NcAppNavigationItem>
			<NcAppNavigationSpacer />
			<NcAppNavigationNewItem key="menu-new-tag"
				:name="t('bookmarks', 'New tag')"
				@new-item="onNewTag">
				<template #icon>
					<TagPlusIcon :size="20" />
				</template>
			</NcAppNavigationNewItem>
			<template v-if="tags && Boolean(tags.length)">
				<NcAppNavigationItem key="menu-tags"
					:name="t('bookmarks', 'Search tags')"
					@click="onSearchTags">
					<template #icon>
						<TagMultipleIcon :size="20" />
					</template>
				</NcAppNavigationItem>
				<NcAppNavigationItem v-for="tag in tags"
					:key="'tag-'+tag.name"
					v-drop-target="{allow: allowDropOnTag, drop: (e) => onDropOnTag(tag.name, e)}"
					:to="tag.route"
					:force-menu="true"
					:edit-label="t('bookmarks', 'Rename')"
					:editable="!isPublic"
					:name="tag.name"
					@update:name="onRenameTag(tag.name, $event)">
					<template #icon>
						<TagIcon :size="20" />
					</template>
					<template #counter>
						<NcCounterBubble :count="tag.count ?? 0" />
					</template>
					<template v-if="!isPublic" #actions>
						<NcActionButton :close-after-click="true" @click="onDeleteTag(tag.name)">
							<template #icon>
								<DeleteIcon :size="20" />
							</template>
							{{ t('bookmarks', 'Delete') }}
						</NcActionButton>
					</template>
				</NcAppNavigationItem>
				<NcAppNavigationItem key="menu-untagged"
					:to="{ name: routes.UNTAGGED }"
					:name="t('bookmarks', 'Untagged')">
					<template #icon>
						<TagOffIcon :size="20" />
					</template>
				</NcAppNavigationItem>
			</template>
		</template>
		<template #footer>
			<template v-if="Number(bookmarksLimit) > 0">
				<NcAppNavigationItem key="menu-limit" :name="t('bookmarks', '{used} bookmarks of {available} available', {used: allBookmarksCount, available: bookmarksLimit})">
					<template #icon>
						<GaugeIcon :size="20" />
					</template>
					<NcProgressBar :value="(allBookmarksCount ?? 0) / bookmarksLimit * 100" />
				</NcAppNavigationItem>
			</template>
			<NcAppNavigationItem key="menu-trashbin"
				:to="{ name: routes.TRASHBIN }"
				:name="t('bookmarks', 'Trash Bin')">
				<template #icon>
					<TrashbinIcon :size="20" />
				</template>
				<template #counter>
					<NcCounterBubble :count="deletedBookmarksCount ?? 0" />
				</template>
			</NcAppNavigationItem>
			<NcAppNavigationItem :name="t('bookmarks', 'Bookmarks Settings')" @click="settingsOpen = !settingsOpen">
				<template #icon>
					<CogIcon :size="20" />
				</template>
			</NcAppNavigationItem>
			<Settings v-model:settings-open="settingsOpen" />
		</template>
	</NcAppNavigation>
</template>

<script>
import { NcActionButton, NcAppNavigation, NcAppNavigationItem, NcAppNavigationNewItem, NcCounterBubble, NcAppNavigationSpacer, NcProgressBar } from '@nextcloud/vue'
import { Hotness, TrashbinIcon, HomeIcon, HistoryIcon, TagOffIcon, LinkVariantOffIcon, ShareVariantIcon, FileDocumentMultipleIcon, TagPlusIcon, TagMultipleIcon, VectorLinkIcon, TagIcon, DeleteIcon, GaugeIcon, CogIcon } from './Icons.js'
import Settings from './Settings.vue'
import { actions, mutations } from '../store/index.js'

export default {
	name: 'Navigation',
	components: {
		NcAppNavigation,
		NcAppNavigationItem,
		NcAppNavigationNewItem,
		NcCounterBubble,
		NcAppNavigationSpacer,
		NcActionButton,
		Settings,
		NcProgressBar,
		HistoryIcon,
		TagOffIcon,
		LinkVariantOffIcon,
		TagPlusIcon,
		TagMultipleIcon,
		FileDocumentMultipleIcon,
		ShareVariantIcon,
		VectorLinkIcon,
		HomeIcon,
		TagIcon,
		DeleteIcon,
		GaugeIcon,
		CogIcon,
		TrashbinIcon,
		Hotness,
	},

	data() {
		return {
			settingsOpen: false,
		}
	},
	computed: {
		tags() {
			return this.$store.state.tags
				? this.$store.state.tags.map(tag => ({
					route: { name: this.routes.TAGS, params: { tags: tag.name } },
					name: tag.name,
					count: tag.count,
				}))
				: null
		},
		allBookmarksCount() {
			return this.$store.state.countsByFolder[-1]
		},
		unavailableBookmarksCount() {
			return this.$store.state.unavailableCount
		},
		deletedBookmarksCount() {
			return this.$store.state.deletedCount
		},
		sharedFoldersCount() {
			return Object.keys(this.$store.state.sharedFoldersById).length
		},
		archivedBookmarksCount() {
			return this.$store.state.archivedCount
		},
		duplicatedBookmarksCount() {
			return this.$store.state.duplicatedCount
		},
		bookmarksLimit() {
			return this.$store.state.settings.limit
		},
		scrapingEnabled() {
			return this.$store.state.settings['privacy.enableScraping'] === 'true'
		},
		archiveEnabled() {
			return this.$store.state.settings['archive.enabled'] && this.$store.state.settings['privacy.enableScraping'] === 'true'
		},
	},

	created() {
	},

	methods: {
		onSearchTags() {
			this.$router.push({ name: this.routes.TAGS })
		},
		onDeleteTag(tag) {
			this.$store.dispatch(actions.DELETE_TAG, tag)
		},
		onRenameTag(oldName, newName) {
			this.$store.dispatch(actions.RENAME_TAG, { oldName, newName })
		},
		onNewTag(tagName) {
			this.$store.commit(mutations.ADD_TAG, tagName)
		},
		allowDropOnTag() {
			return !this.$store.state.selection.folders.length && this.$store.state.selection.bookmarks.length
		},
		onDropOnTag(tagName) {
			this.$store.dispatch(actions.TAG_SELECTION, { tags: [tagName], originalTags: [] })
		},
	},
}
</script>
<style>

.navigation .dropTarget--available {
	background: var(--color-primary-element-light);
}

.navigation .dropTarget--active {
	background: var(--color-primary-element-light);
}
</style>
