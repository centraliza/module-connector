/**
 * Reloads a listing every few seconds, keeping its filters, sorting and page: the Live page of Centraliza Connector.
 *
 * It asks the data storage directly with refresh: true, so the grid neither shows its spinner nor answers from its
 * cache. The next reload is scheduled only after the last one answered, so requests never pile up. It skips while
 * the tab is hidden, stops at the first error (the provider would open one alert per failure) and pauses after
 * 30 minutes, so an open tab does not keep the admin session alive forever.
 */
define(['uiElement', 'mage/translate'], function (Element, $t) {
    'use strict';

    return Element.extend({
        defaults: {
            template: 'Centraliza_Connector/grid/auto-refresh',
            displayArea: 'dataGridActions',
            interval: 5000,
            maxRunMs: 1800000,
            running: true,
            buttonLabel: '',
            statusText: '',
            modules: {
                source: '${ $.provider }'
            },
            tracks: {
                running: true,
                buttonLabel: true,
                statusText: true
            }
        },

        initialize: function () {
            this._super();
            this.startedAt = Date.now();
            this.lastUpdate = Date.now();
            this.reason = '';
            this.ticker = setInterval(this.render.bind(this), 1000);
            this.render();
            this.schedule();

            return this;
        },

        schedule: function () {
            clearTimeout(this.timer);
            if (this.running) {
                this.timer = setTimeout(this.refresh.bind(this), this.interval);
            }
        },

        refresh: function () {
            var source = this.source();

            if (!this.running) {
                return;
            }
            if (Date.now() - this.startedAt > this.maxRunMs) {
                this.pause('idle');

                return;
            }
            if (document.hidden || !source) {
                this.schedule();

                return;
            }
            source.storage().getData(source.params, {refresh: true})
                .done(function (data) {
                    source.onReload(data);
                    this.lastUpdate = Date.now();
                    this.render();
                    this.schedule();
                }.bind(this))
                .fail(function (xhr) {
                    if (xhr && xhr.statusText === 'abort') {
                        this.schedule();

                        return;
                    }
                    this.pause('error');
                }.bind(this));
        },

        pause: function (reason) {
            clearTimeout(this.timer);
            this.running = false;
            this.reason = reason || 'manual';
            this.render();
        },

        resume: function () {
            this.running = true;
            this.reason = '';
            this.startedAt = Date.now();
            this.render();
            this.refresh();
        },

        toggle: function () {
            if (this.running) {
                this.pause('manual');
            } else {
                this.resume();
            }
        },

        render: function () {
            var seconds = Math.max(0, Math.round((Date.now() - this.lastUpdate) / 1000));

            this.buttonLabel = this.running ? $t('Pause') : $t('Resume');
            if (this.running) {
                this.statusText = $t('Live · updated %1 s ago').replace('%1', seconds);
            } else if (this.reason === 'idle') {
                this.statusText = $t('Paused after 30 minutes, so the admin session can expire.');
            } else if (this.reason === 'error') {
                this.statusText = $t('Paused: the last update failed. Reload the page if the session expired.');
            } else {
                this.statusText = $t('Paused.');
            }
        }
    });
});
