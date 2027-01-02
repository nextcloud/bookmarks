/*
 * Copyright (c) 2023. The Nextcloud Bookmarks contributors.
 *
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 */
import { registerWidget, registerCustomPickerElement, NcCustomPickerRenderResult } from '@nextcloud/vue/components/NcRichText'
import { createApp } from 'vue'
import BookmarkReferenceWidget from './components/BookmarkReferenceWidget.vue'

import { translate, translatePlural } from '@nextcloud/l10n'

__webpack_nonce__ = btoa(OC.requestToken) // eslint-disable-line
__webpack_public_path__ = OC.linkTo('bookmarks', 'js/') // eslint-disable-line

/**
 * @param {object} component The root component
 * @param {object} props The props and event listeners of the root component
 */
function createReferenceApp(component, props) {
	const app = createApp(component, props)
	app.config.globalProperties.t = translate
	app.config.globalProperties.n = translatePlural
	return app
}

const widgetApps = new WeakMap()

registerWidget('bookmarks-bookmark', (el, { richObjectType, richObject, accessible }) => {
	// trick to change the wrapper element size, otherwise it always is 100%
	// which is not very nice with a simple card
	el.parentNode.style['max-width'] = '400px'
	el.parentNode.style['margin-left'] = '0'
	el.parentNode.style['margin-right'] = '0'

	const app = createReferenceApp(BookmarkReferenceWidget, { richObjectType, richObject, accessible })
	app.mount(el)
	widgetApps.set(el, app)
}, (el) => {
	widgetApps.get(el)?.unmount()
	widgetApps.delete(el)
})

registerCustomPickerElement('bookmarks-ref-bookmarks', async (el) => {
	const { default: CustomPickerElement } = await import('./components/CustomPickerElement.vue')

	// The picker listens to DOM events on the element of the render result
	const app = createReferenceApp(CustomPickerElement, {
		onSubmit: (link) => el.dispatchEvent(new CustomEvent('submit', { detail: link })),
		onCancel: () => el.dispatchEvent(new CustomEvent('cancel')),
	})
	app.mount(el)
	return new NcCustomPickerRenderResult(el, app)
}, (el, renderResult) => {
	renderResult.object.unmount()
})
