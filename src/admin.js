/*
 * Copyright (c) 2020-2024. The Nextcloud Bookmarks contributors.
 *
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */
import { createApp } from 'vue'
import App from './components/ViewAdmin.vue'
import store from './store/index.js'
import AppGlobal from './mixins/AppGlobal.js'
import { createStore } from 'vuex'

const BookmarksApp = (global.Bookmarks = createApp(App)
	.use(createStore(store))
	.mixin(AppGlobal)
	.mount('#bookmarks'))

export default BookmarksApp
