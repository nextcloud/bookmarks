/*
 * Copyright (c) 2020-2024. The Nextcloud Bookmarks contributors.
 *
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */

'use strict'

import PackageJson from '../package.json'

const { version } = PackageJson
const rev = '#1'

// Cache Storage is shared by the whole origin, so all our caches carry a
// `bookmarks-` prefix and we only ever clean up caches with that prefix.
const CACHE_PREFIX = 'bookmarks-'
const DYNAMIC_CACHE = `${CACHE_PREFIX}dynamic-${version}` + rev
const STATIC_CACHE = `${CACHE_PREFIX}static-${version}` + rev
// Filled by main.js; must survive service worker updates
const JS_CACHE = `${CACHE_PREFIX}js`
const CURRENT_CACHES = [STATIC_CACHE, DYNAMIC_CACHE, JS_CACHE]
// Cache names used by older versions of this app, before CACHE_PREFIX
const LEGACY_CACHE_PATTERN = /^(static|dynamic)-cache-v?\d+\.\d+\.\d+(-[\w.]+)?#\d+$/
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

// caches.match() would search every cache on the origin, including other apps'
async function matchOwnCaches(request) {
	for (const name of CURRENT_CACHES) {
		if (!(await caches.has(name))) {
			continue
		}
		const cache = await caches.open(name)
		const response = await cache.match(request)
		if (response) {
			return response
		}
	}
	return undefined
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
				const isOurs = key.startsWith(CACHE_PREFIX) || LEGACY_CACHE_PATTERN.test(key)
				if (isOurs && !CURRENT_CACHES.includes(key)) {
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
			return matchOwnCaches(event.request)
		}),
	)
})
