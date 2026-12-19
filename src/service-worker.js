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
// Bookmark favicons; not versioned, so they survive app updates
const ICONS_CACHE = `${CACHE_PREFIX}icons`
const CURRENT_CACHES = [STATIC_CACHE, DYNAMIC_CACHE, ICONS_CACHE, JS_CACHE]
// Cache names used by older versions of this app, before CACHE_PREFIX
const LEGACY_CACHE_PATTERN = /^(static|dynamic)-cache-v?\d+\.\d+\.\d+(-[\w.]+)?#\d+$/
// Entry caps, trimmed oldest first. Sized for libraries of 10k+ bookmarks:
// - dynamic: app shell + API responses. Bookmark lists come in pages of 100,
//   cached per sort/folder/tag/search, so one full view of 10k bookmarks is
//   ~100 entries (~50-100 KB each); 2000 leaves room for many views.
// - icons: one ~5 KB favicon per bookmark, ~50 MB for 10k.
const MAX_ENTRIES = {
	[DYNAMIC_CACHE]: 2000,
	[ICONS_CACHE]: 10000,
}
// Only trim once this fraction of the cap has been written since the last
// trim, since cache.keys() on a large cache is expensive.
const TRIM_THRESHOLD = 0.1
// Preview images are large (~100 KB each, ~1 GB for 10k bookmarks) and are
// served with a 7-day max-age, so we leave them to the browser's HTTP cache.
const PREVIEW_PATTERN = /\/bookmark\/\d+\/image$/
const FAVICON_PATTERN = /\/bookmark\/\d+\/favicon$/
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

/**
 * Only cache successful same-origin responses within our scope; opaque,
 * cross-origin, partial (206) and error responses are left alone.
 *
 * @param {Request} request The request
 * @param {Response} response The network response
 * @return {boolean}
 */
function shouldCache(request, response) {
	return request.method === 'GET'
		&& response.ok
		&& response.status !== 206
		&& response.type === 'basic'
		&& request.url.startsWith(self.registration.scope)
}

/**
 * Delete the oldest entries of a cache until at most maxEntries remain.
 * cache.keys() returns entries in insertion order.
 *
 * @param {string} name The cache name
 * @param {number} maxEntries Maximum number of entries to keep
 */
async function trimCache(name, maxEntries) {
	const cache = await caches.open(name)
	const keys = await cache.keys()
	await Promise.all(keys.slice(0, Math.max(0, keys.length - maxEntries)).map((key) => cache.delete(key)))
}

// Writes since the last trim, and the running trim, per cache. Kept in memory
// only: if the worker is stopped the count restarts, which only delays a trim.
const writesSinceTrim = {}
const runningTrims = {}

/**
 * Trim a cache once enough entries have been written since the last trim.
 *
 * @param {string} name The cache name
 */
async function maybeTrimCache(name) {
	const maxEntries = MAX_ENTRIES[name]
	writesSinceTrim[name] = (writesSinceTrim[name] || 0) + 1
	if (writesSinceTrim[name] < maxEntries * TRIM_THRESHOLD || runningTrims[name]) {
		return
	}
	writesSinceTrim[name] = 0
	runningTrims[name] = trimCache(name, maxEntries)
	try {
		await runningTrims[name]
	} finally {
		delete runningTrims[name]
	}
}

/**
 * Store a response in the given cache. Failures (quota, unsupported
 * responses) are logged and otherwise ignored.
 *
 * @param {string} name The cache name
 * @param {Request} request The request
 * @param {Response} response The response to store
 */
async function putInCache(name, request, response) {
	try {
		const cache = await caches.open(name)
		await cache.put(request, response)
		await maybeTrimCache(name)
	} catch (e) {
		console.debug('Failed to cache', { request, error: e })
	}
}

self.addEventListener('fetch', (event) => {
	if (event.request.method !== 'GET' || PREVIEW_PATTERN.test(new URL(event.request.url).pathname)) {
		// Let the browser handle it
		return
	}
	event.respondWith((async () => {
		try {
			const response = await fetch(event.request)
			if (shouldCache(event.request, response)) {
				// Don't delay the response, and don't let a failed write discard it
				const cacheName = FAVICON_PATTERN.test(new URL(event.request.url).pathname) ? ICONS_CACHE : DYNAMIC_CACHE
				event.waitUntil(putInCache(cacheName, event.request, response.clone()))
			}
			return response
		} catch (e) {
			console.debug(e)
			console.debug('Hitting cache', { request: event.request })
			const cached = await matchOwnCaches(event.request)
			return cached ?? Response.error()
		}
	})())
})
