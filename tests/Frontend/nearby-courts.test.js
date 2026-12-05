import assert from 'node:assert/strict';
import test from 'node:test';
import {
    initNearbyCourtSearch,
    nearbyLocationErrorMessage,
    nearbySearchCoordinates,
} from '../../resources/js/nearby-courts.js';

test('nearby searches use neighborhood-level coordinates', () => {
    assert.deepEqual(nearbySearchCoordinates({ latitude: '14.5547123', longitude: '121.0244567' }), {
        latitude: '14.5547',
        longitude: '121.0245',
    });
    assert.equal(nearbySearchCoordinates({ latitude: 'invalid', longitude: 121 }), null);
});

test('nearby search does not request location or submit while filters mount during scrolling', () => {
    let geolocationAccesses = 0;
    let submits = 0;
    const button = { addEventListener() {} };
    const latitude = { value: '' };
    const longitude = { value: '' };
    const fallbackRadius = { toggleAttribute() {} };
    const radius = {
        querySelector(selector) {
            return selector === 'select' ? fallbackRadius : null;
        },
    };
    const status = { textContent: '' };
    const form = { requestSubmit() { submits += 1; } };
    const root = {
        closest() { return form; },
        querySelector(selector) {
            return {
                '[data-use-current-location]': button,
                '[data-nearby-latitude]': latitude,
                '[data-nearby-longitude]': longitude,
                '[data-nearby-radius]': radius,
                '[data-nearby-status]': status,
                '[data-clear-current-location]': null,
            }[selector] ?? null;
        },
    };
    const documentRef = { querySelectorAll() { return [root]; } };
    const navigatorRef = {
        get geolocation() {
            geolocationAccesses += 1;
            throw new Error('Location should only be read after a button click.');
        },
    };

    initNearbyCourtSearch(documentRef, navigatorRef);

    assert.equal(geolocationAccesses, 0);
    assert.equal(submits, 0);
    assert.match(status.textContent, /Use your location/i);
});

test('nearby location errors give the player a useful fallback', () => {
    assert.match(nearbyLocationErrorMessage({ code: 1 }), /browser settings/i);
    assert.match(nearbyLocationErrorMessage({ code: 2 }), /location service/i);
    assert.match(nearbyLocationErrorMessage({ code: 3 }), /took too long/i);
    assert.match(nearbyLocationErrorMessage({ code: 'unsupported' }), /filter courts by city/i);
});
