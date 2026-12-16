/*
 * Copyright (c) 2020-2024. The Nextcloud Bookmarks contributors.
 *
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */

'use strict'

import PackageJson from '../package.json'

const { version } = PackageJson
const rev = '#1'

const DYNAMIC_PREFIX = 'dynamic-cache-'
const STATIC_PREFIX = 'static-cache-'
const DYNAMIC_CACHE = DYNAMIC_PREFIX + version + rev
const STATIC_CACHE = STATIC_PREFIX + version + rev
const FILES_TO_CACHE = [
	'./',
]

// cache.addAll()/cache.put() reject for responses that were redirected or
// aren't 2xx, which would abort the whole installation. Fetch each shell URL
// ourselves, rebuild a clean (non-redirected) Response, and tolerate failures.
async function precache(cache, url) {
	const response = await fetch(url, { redirect: 'follow' })
	if (!response.ok) {
		throw new Error(`Failed to precache ${url}: ${response.status}`)
	}
	const body = await response.blob()
	await cache.put(url, new Response(body, {
		status: response.status,
		statusText: response.statusText,
		headers: response.headers,
	}))
}

self.addEventListener('install', (evt) => {
	evt.waitUntil(
		caches.open(STATIC_CACHE).then((cache) => {
			return Promise.allSettled(FILES_TO_CACHE.map((url) => precache(cache, url)))
		}),
	)
	self.skipWaiting()
})

self.addEventListener('activate', (evt) => {
	evt.waitUntil(
		caches.keys().then((keyList) => {
			return Promise.all(keyList.map((key) => {
				const isBookmarksCache = key.startsWith(STATIC_PREFIX) || key.startsWith(DYNAMIC_PREFIX)
				if (isBookmarksCache && key !== STATIC_CACHE && key !== DYNAMIC_CACHE) {
					return caches.delete(key)
				}
				return Promise.resolve()
			}))
		}),
	)
	self.clients.claim()
})

self.addEventListener('fetch', (event) => {
	event.respondWith(
		fetch(event.request).then(response => {
			const clonedResponse = response.clone()
			if (event.request.method !== 'GET') {
				return response
			}
			console.debug('Caching', { request: event.request })
			return caches.open(DYNAMIC_CACHE).then(cache => {
				return cache.put(event.request, clonedResponse)
			}).then(() => {
				return response
			})
		}).catch((e) => {
			console.debug(e)
			console.debug('Hitting cache', { request: event.request })
			return caches.match(event.request)
		}),
	)
})
