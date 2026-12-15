// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Passkey sign-in and registration in the browser.
 *
 * @module     core_auth/passkey
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {getString} from 'core/str';
import Notification from 'core/notification';

const BINARY_PREFIX = '=?BINARY?B?';
const BINARY_SUFFIX = '?=';

/**
 * Converts the server's options, where binary values are encoded strings, into what the WebAuthn API expects.
 *
 * @param {*} value
 * @returns {*}
 */
const decodeOptions = (value) => {
    if (typeof value === 'string' && value.startsWith(BINARY_PREFIX) && value.endsWith(BINARY_SUFFIX)) {
        const binary = window.atob(value.slice(BINARY_PREFIX.length, -BINARY_SUFFIX.length));
        return Uint8Array.from(binary, (character) => character.charCodeAt(0)).buffer;
    }
    if (Array.isArray(value)) {
        return value.map(decodeOptions);
    }
    if (value && typeof value === 'object') {
        return Object.fromEntries(Object.entries(value).map(([key, item]) => [key, decodeOptions(item)]));
    }
    return value;
};

/**
 * Encodes binary data as base64.
 *
 * @param {ArrayBuffer|null} buffer
 * @returns {string}
 */
const encode = (buffer) => {
    if (!buffer) {
        return '';
    }
    return window.btoa(Array.from(new Uint8Array(buffer), (byte) => String.fromCharCode(byte)).join(''));
};

/**
 * Whether the browser supports passkeys.
 *
 * @returns {boolean}
 */
const isSupported = () => typeof window.PublicKeyCredential === 'function' && !!navigator.credentials;

/**
 * Reports an error, except when the person cancelled the browser prompt.
 *
 * @param {Error} error
 * @returns {Promise}
 */
const reportError = (error) => {
    if (error.name === 'NotAllowedError' || error.name === 'AbortError') {
        return Promise.resolve();
    }
    return getString('passkeyinvalid', 'core_auth')
        .then((message) => Notification.addNotification({message, type: 'error'}))
        .catch(Notification.exception);
};

/**
 * Sets up the "Sign in with a passkey" button of the login page.
 *
 * @param {string} formSelector The passkey sign-in form.
 */
export const initLogin = (formSelector) => {
    const form = document.querySelector(formSelector);
    const button = form?.querySelector('[data-action="passkey-login"]');
    if (!button) {
        return;
    }
    if (!isSupported()) {
        form.hidden = true;
        return;
    }
    button.addEventListener('click', async() => {
        try {
            const credential = await navigator.credentials.get(decodeOptions(JSON.parse(button.dataset.options)));
            form.elements.passkeycredential.value = JSON.stringify({
                id: encode(credential.rawId),
                clientDataJSON: encode(credential.response.clientDataJSON),
                authenticatorData: encode(credential.response.authenticatorData),
                signature: encode(credential.response.signature),
                userHandle: encode(credential.response.userHandle),
            });
            form.submit();
        } catch (error) {
            await reportError(error);
        }
    });
};

/**
 * Sets up the "Add a passkey" form: the browser creates the credential before the form is submitted.
 *
 * @param {string} formSelector The registration form.
 * @param {string} options JSON options for navigator.credentials.create().
 */
export const initRegister = (formSelector, options) => {
    const form = document.querySelector(formSelector);
    if (!form) {
        return;
    }
    if (!isSupported()) {
        getString('passkeynotsupported', 'core_auth').then((message) => {
            Notification.addNotification({message, type: 'warning'});
            form.querySelectorAll('input, button').forEach((element) => {
                element.disabled = true;
            });
            return message;
        }).catch(Notification.exception);
        return;
    }
    let created = false;
    form.addEventListener('submit', async(event) => {
        if (created || event.submitter?.name === 'cancel') {
            return;
        }
        event.preventDefault();
        // Never resend a credential from an earlier, failed attempt: each attempt creates a new one.
        form.elements.credential.value = '';
        if (!form.reportValidity()) {
            return;
        }
        try {
            const credential = await navigator.credentials.create(decodeOptions(JSON.parse(options)));
            form.elements.credential.value = JSON.stringify({
                id: encode(credential.rawId),
                clientDataJSON: encode(credential.response.clientDataJSON),
                attestationObject: encode(credential.response.attestationObject),
            });
            created = true;
            form.requestSubmit(event.submitter);
        } catch (error) {
            await reportError(error);
        }
    });
};
