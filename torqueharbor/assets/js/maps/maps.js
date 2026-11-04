/**
 * Explicitly activated Google Places search with permanent manual-address fallback.
 * No location tracking, client travel prices or automatic provider bootstrap.
 */
(function (window, document) {
    'use strict';
    var loader = null;
    var loadedKey = '';

    function load(config) {
        if (loader) {
            return loadedKey === config.browserKey ? loader : window.Promise.reject(new Error('maps_account_changed'));
        }
        if (window.google && window.google.maps) {
            return window.Promise.reject(new Error('maps_loader_conflict'));
        }
        loadedKey = config.browserKey;
        loader = new window.Promise(function (resolve, reject) {
            var script = document.createElement('script');
            var timer = window.setTimeout(function () {
                reject(new Error('maps_load_timeout'));
            }, 15000);
            window.tqhMapsLoaded = function () {
                window.clearTimeout(timer);
                if (window.google && window.google.maps && window.google.maps.importLibrary) {
                    resolve(window.google.maps);
                } else {
                    reject(new Error('maps_load_invalid'));
                }
            };
            script.async = true;
            script.src = 'https://maps.googleapis.com/maps/api/js?key=' + encodeURIComponent(config.browserKey) + '&v=quarterly&loading=async&libraries=places,marker&callback=tqhMapsLoaded';
            script.onerror = function () {
                window.clearTimeout(timer);
                reject(new Error('maps_load_failed'));
            };
            document.head.appendChild(script);
        });
        return loader;
    }

    function attribution(root, providers) {
        var container = root.querySelector('[data-tqh-maps-attributions]');
        if (!container) {
            container = document.createElement('p');
            container.setAttribute('data-tqh-maps-attributions', '');
            container.className = 'tqh-maps__attributions';
            root.appendChild(container);
        }
        container.textContent = '';
        (providers || []).forEach(function (provider) {
            var item;
            if (typeof provider.provider !== 'string') {
                return;
            }
            item = document.createElement(/^https:\/\//i.test(provider.providerURI || '') ? 'a' : 'span');
            item.textContent = provider.provider;
            if (item.tagName.toLowerCase() === 'a') {
                item.href = provider.providerURI;
                item.rel = 'noopener noreferrer';
            }
            container.appendChild(item);
            container.appendChild(document.createTextNode(' '));
        });
    }

    function mount(root, config) {
        var input = root.querySelector('[data-tqh-manual-address]');
        var button = root.querySelector('[data-tqh-maps-load]');
        var status = root.querySelector('[data-tqh-maps-status]');
        var search = root.querySelector('[data-tqh-maps-search]');
        var canvas = root.querySelector('[data-tqh-maps-canvas]');
        var marker = null;
        var generation = 0;
        var detached = false;
        var widget = null;
        var clicked = false;
        var map = null;
        var handle = null;

        function failed() {
            if (detached) {
                return;
            }
            canvas.hidden = true;
            status.textContent = config.failed;
            if (marker) {
                marker.map = null;
            }
        }

        function manual() {
            generation += 1;
            canvas.hidden = true;
            attribution(root, []);
            if (marker) {
                marker.map = null;
            }
        }

        function select(event) {
            var version = ++generation;
            var place;
            if (!event.placePrediction || !event.placePrediction.toPlace) {
                failed();
                return;
            }
            place = event.placePrediction.toPlace();
            place.fetchFields({fields: ['formattedAddress', 'location', 'attributions']}).then(function () {
                var latitude;
                var longitude;
                if (detached || version !== generation) {
                    return;
                }
                if (!place.location || typeof place.formattedAddress !== 'string' || !place.formattedAddress || place.formattedAddress.length > 2000) {
                    failed();
                    return;
                }
                latitude = place.location.lat();
                longitude = place.location.lng();
                if (!isFinite(latitude) || !isFinite(longitude) || Math.abs(latitude) > 90 || Math.abs(longitude) > 180) {
                    failed();
                    return;
                }
                input.value = place.formattedAddress;
                input.dispatchEvent(new window.Event('input', {bubbles: true}));
                canvas.hidden = false;
                if (!map) {
                    map = new window.google.maps.Map(canvas, {center: place.location, zoom: 16, mapId: config.mapId});
                    marker = new window.google.maps.marker.AdvancedMarkerElement({map: map, position: place.location});
                } else {
                    map.setCenter(place.location);
                    marker.position = place.location;
                    marker.map = map;
                }
                attribution(root, place.attributions);
                status.textContent = config.ready;
                root.dispatchEvent(new window.CustomEvent('tqh:maps-address', {bubbles: true, detail: {address: input.value}}));
            }).catch(failed);
        }

        function start() {
            if (clicked || detached) {
                return;
            }
            clicked = true;
            button.disabled = true;
            status.textContent = config.loading;
            load(config).then(function (maps) {
                return maps.importLibrary('places');
            }).then(function () {
                return window.google.maps.importLibrary('marker');
            }).then(function () {
                if (detached) {
                    return;
                }
                widget = new window.google.maps.places.PlaceAutocompleteElement();
                widget.addEventListener('gmp-select', select);
                widget.addEventListener('gmp-error', failed);
                search.appendChild(widget);
                status.textContent = config.ready;
                widget.focus();
            }).catch(failed);
        }

        if (!input || !status || !search || !canvas || !config || config.enabled !== true || !button || !/^[A-Za-z0-9_-]{20,256}$/.test(config.browserKey || '') || !/^[a-fA-F0-9]{8,64}$/.test(config.mapId || '')) {
            if (root.tqhMapsHandle) {
                root.tqhMapsHandle.destroy();
            }
            return window.Promise.resolve({state: 'manual'});
        }
        if (root.getAttribute('data-tqh-maps-mounted') === '1') {
            return window.Promise.resolve(root.tqhMapsHandle);
        }
        root.setAttribute('data-tqh-maps-mounted', '1');
        input.addEventListener('input', manual);
        button.addEventListener('click', start);
        handle = {state: 'waiting', destroy: function () {
            detached = true;
            generation += 1;
            input.removeEventListener('input', manual);
            button.removeEventListener('click', start);
            if (widget) {
                widget.removeEventListener('gmp-select', select);
                widget.removeEventListener('gmp-error', failed);
                widget.remove();
            }
            if (marker) {
                marker.map = null;
            }
            if (map && window.google.maps.event) {
                window.google.maps.event.clearInstanceListeners(map);
            }
            canvas.textContent = '';
            canvas.hidden = true;
            button.disabled = false;
            attribution(root, []);
            map = null;
            marker = null;
            widget = null;
            root.removeAttribute('data-tqh-maps-mounted');
            root.tqhMapsHandle = null;
        }};
        root.tqhMapsHandle = handle;
        return window.Promise.resolve(handle);
    }

    function initialize() {
        Array.prototype.forEach.call(document.querySelectorAll('[data-tqh-maps]'), function (root) {
            var config;
            try {
                config = JSON.parse(root.getAttribute('data-tqh-maps'));
            } catch (error) {
                config = {enabled: false};
            }
            mount(root, config);
        });
    }

    window.tqhMaps = {mount: mount};
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initialize);
    } else {
        initialize();
    }
}(window, document));
