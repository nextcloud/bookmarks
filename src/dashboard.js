/*
 * Copyright (c) 2020-2024. The Nextcloud Bookmarks contributors.
 *
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */

import { createApp } from 'vue'
import store from './store/index.js'
import AppGlobal from './mixins/AppGlobal.js'
import DashboardRecent from './components/DashboardRecent.vue'
import DashboardFrequent from './components/DashboardFrequent.vue'
import { createStore } from 'vuex'
import deepClone from 'clone-deep'

/**
 * @param {object} widget The widget component
 * @param {HTMLElement} el The element to mount the widget in
 */
function mountWidget(widget, el) {
	return createApp(widget)
		.use(createStore(deepClone(store)))
		.mixin(AppGlobal)
		.mount(el)
}

document.addEventListener('DOMContentLoaded', () => {
	OCA.Dashboard.register('bookmarks.recent', (el) => {
		global.BookmarksRecent = mountWidget(DashboardRecent, el)
	})
	OCA.Dashboard.register('bookmarks.frequent', (el) => {
		global.BookmarksFrequent = mountWidget(DashboardFrequent, el)
	})
})
