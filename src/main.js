/*
 * Copyright (c) 2020-2024. The Nextcloud Bookmarks contributors.
 *
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */
import { createApp } from 'vue'
import { createStore } from 'vuex'
import App from './App.vue'
import router from './router.js'
import storeOptions from './store/index.js'
import AppGlobal from './mixins/AppGlobal.js'
import DropTarget from './directives/drop-target.js'
import { subscribe } from '@nextcloud/event-bus'
import { generateFilePath, generateUrl } from '@nextcloud/router'

const store = createStore(storeOptions)

subscribe('nextcloud:unified-search.search', ({ query }) => {
	router.push({ name: store.getters.getRoutes().SEARCH, params: { folder: -1, search: query } })
})
subscribe('nextcloud:unified-search.reset', () => {
	router.push({ name: store.getters.getRoutes().HOME })
})

const BookmarksApp = (global.Bookmarks = createApp(App)
	.use(store)
	.use(router)
	.mixin(AppGlobal)
	.directive('drop-target', DropTarget)
	.mount('#content'))

if ('serviceWorker' in navigator) {
	navigator.serviceWorker.register(generateUrl('/apps/bookmarks/service-worker.js', {}, {
		noRewrite: true,
	}), {
		scope: generateUrl('/apps/bookmarks', {}, {
			noRewrite: true,
		}),
	})
		.then(() => {
			console.info('ServiceWorker registered')
		})
		.catch(er => console.error(er))

	window.caches.open('bookmarks-js').then(async cache => {
		const url = generateFilePath('bookmarks', '', 'js/bookmarks-main.js')
		cache.put(url, await fetch(url))
	})
} else {
	console.warn('ServiceWorker not supported')
}

export default BookmarksApp
