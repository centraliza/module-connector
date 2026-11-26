/**
 * The health panel of the Centraliza dashboard: asks the health action every few seconds and redraws the verdict,
 * the tiles, the charts and the tables in place. Stops while the tab is hidden, after a while without anyone using
 * the page (an open tab must not keep the admin session alive), and when the session expires.
 */
define(['jquery', 'chartJs'], function ($, Chart) {
    'use strict';

    var COLORS = {
        good: '#0ca30c',
        warn: '#fab219',
        bad: '#d03b3b',
        neutral: '#a8a7a0',
        simulated: '#6250d6',
        primary: '#2a78d6',
        secondary: '#eb6834',
        grid: '#ebeae6',
        axis: '#6f6e69',
        surface: '#ffffff'
    };
    var ICONS = {ok: '✓', warn: '!', bad: '✕', off: '–'};
    var STORAGE_KEY = 'centraliza-health-range';

    return function (config, element) {
        var root = $(element),
            labels = config.labels || {},
            names = config.names || {streams: {}, verbs: {}, messages: {}},
            locale = config.locale || 'pt-BR',
            timeZone = config.timezone || undefined,
            range = config.range,
            charts = {},
            timer = null,
            request = null,
            state = 'live',
            failures = 0,
            lastReport = null,
            receivedAt = 0,
            lastInteraction = Date.now(),
            numberFormat = new Intl.NumberFormat(locale),
            percentFormat = new Intl.NumberFormat(locale, {style: 'percent', maximumFractionDigits: 1}),
            moneyFull = new Intl.NumberFormat(locale, {style: 'currency', currency: 'BRL', maximumFractionDigits: 0}),
            moneyCompact = new Intl.NumberFormat(locale, {style: 'currency', currency: 'BRL', notation: 'compact', maximumFractionDigits: 1});

        /* Text helpers: every value goes in as text, never as markup. */

        function t(key) {
            var text = labels[key] || key,
                args = Array.prototype.slice.call(arguments, 1);

            return text.replace(/%(\d+)/g, function (match, index) {
                var value = args[index - 1];

                return value === undefined ? match : String(value);
            });
        }

        function number(value) {
            return value === null || value === undefined ? '—' : numberFormat.format(value);
        }

        function pct(value) {
            return value === null || value === undefined ? '—' : percentFormat.format(value);
        }

        /** Friendly name for a by-type row: "Orders · update" or "Cart reminder". */
        function typeName(row) {
            var parts;

            if (row.channel === 'message') {
                return names.messages[row.type] || row.type;
            }
            parts = String(row.type).split('.');

            return (names.streams[parts[0]] || parts[0]) + (parts[1] ? ' · ' + (names.verbs[parts[1]] || parts[1]) : '');
        }

        /** Order (prefix 'order') or cart (prefix 'cart') WhatsApp messages summed over the period. */
        function messageTotals(byType, prefix) {
            var sent = 0,
                failed = 0;

            $.each(byType, function (i, row) {
                if (row.channel !== 'message' || String(row.type).indexOf(prefix) !== 0) {
                    return;
                }
                sent += (row.messages_sent || 0) + (row.messages_simulated || 0);
                failed += row.messages_failed || 0;
            });

            return {sent: sent, failed: failed};
        }

        function setLine(el, show, text) {
            if (show) {
                el.text(text).show();
            } else {
                el.text('').hide();
            }
        }

        /** A tiny inline-SVG sparkline, stretched to the container; stroke stays crisp. */
        function sparkline(el, data, color) {
            var vals = $.map(data, function (v) { return v === null || v === undefined ? 0 : v; }),
                n = vals.length,
                w = 100,
                h = 28,
                max = Math.max.apply(null, vals.concat([1])),
                pts;

            if (n < 2) {
                el.empty();

                return;
            }
            pts = $.map(vals, function (v, i) {
                return (i / (n - 1) * w).toFixed(1) + ',' + (h - 2 - (v / max) * (h - 4)).toFixed(1);
            });
            el.html('<svg viewBox="0 0 ' + w + ' ' + h + '" preserveAspectRatio="none">'
                + '<path d="M0,' + h + ' L' + pts.join(' L') + ' L' + w + ',' + h + ' Z" fill="' + color + '22"/>'
                + '<path d="M' + pts.join(' L') + '" fill="none" stroke="' + color + '" stroke-width="1.5" vector-effect="non-scaling-stroke"/>'
                + '</svg>');
        }

        function duration(seconds) {
            seconds = Math.max(0, Math.round(seconds));
            if (seconds < 60) {
                return t('seconds', seconds);
            }
            if (seconds < 3600) {
                return t('minutes', Math.floor(seconds / 60));
            }
            if (seconds < 172800) {
                return t('hours', Math.floor(seconds / 3600));
            }

            return t('days', Math.floor(seconds / 86400));
        }

        /** How long ago a time of the report was, on the clock of the server. */
        function ago(timestamp, precise) {
            var age;

            if (!timestamp || !lastReport) {
                return t('never');
            }
            age = lastReport.generated_at - timestamp + (Date.now() - receivedAt) / 1000;
            // The activity is counted by minute: under a minute it is "just now".
            if (!precise && age < 60) {
                return t('justNow');
            }

            return t('ago', duration(age));
        }

        function dateFormat(step) {
            var options = {timeZone: timeZone, hour: '2-digit', minute: '2-digit'};

            if (step >= 86400) {
                options = {timeZone: timeZone, day: '2-digit', month: '2-digit'};
            } else if (step >= 7200) {
                options = {timeZone: timeZone, day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit'};
            }

            return new Intl.DateTimeFormat(locale, options);
        }

        function stamp(timestamp) {
            return new Intl.DateTimeFormat(locale, {
                timeZone: timeZone, day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit'
            }).format(new Date(timestamp * 1000));
        }

        function cell(text, className) {
            return $('<td/>').addClass(className || '').text(text === null || text === undefined ? '—' : text);
        }

        function tile(name, value, sub, level) {
            var box = root.find('[data-tile="' + name + '"]');

            box.find('[data-value]').text(value);
            box.find('[data-sub]').text(sub || '');
            if (level) {
                box.attr('data-level', level);
            } else {
                box.removeAttr('data-level');
            }

            return box;
        }

        /* Rendering */

        function renderVerdict(status) {
            var verdict = root.find('[data-role="verdict"]'),
                list = root.find('[data-role="reasons"]').empty(),
                level = status.level;

            verdict.attr('data-level', level);
            root.find('[data-role="verdict-icon"]').text(ICONS[level] || '');
            root.find('[data-role="verdict-title"]').text(t(level));
            if (!status.reasons.length) {
                list.append($('<li/>').attr('data-level', 'ok').text(t('okDetail')));
            }
            $.each(status.reasons, function (i, reason) {
                var item = $('<li/>').attr('data-level', reason.level).text(reason.text);

                if (reason.link && config.links && config.links[reason.link]) {
                    item.append(' ').append($('<a/>').attr('href', config.links[reason.link]).text(t('see')));
                }
                list.append(item);
            });
        }

        /** The three capability cards: what the module does for the store. */
        function renderCards(report) {
            var now = report.now,
                totals = report.window.totals,
                byType = report.window.by_type,
                sync = root.find('[data-cap="sync"]'),
                notif = root.find('[data-cap="notif"]'),
                cart = root.find('[data-cap="cart"]'),
                waitingSync = (now.held ? now.held.count : 0)
                    + (now.queue && typeof now.queue.waiting === 'number' ? now.queue.waiting : 0),
                order = messageTotals(byType, 'order'),
                carts = messageTotals(byType, 'cart'),
                env = now.environment === 'staging' ? t('envStaging') : t('envProduction');

            root.find('[data-role="test-mode"]').prop('hidden', now.live !== false);

            sync.attr('data-level', !now.reporting ? 'off'
                : (now.queue && now.queue.stalled ? 'bad' : (now.quarantined > 0 ? 'warn' : 'ok')));
            sync.find('[data-main]').text(!now.reporting ? t('syncOff')
                : (now.last.delivered ? t('syncUpdated', ago(now.last.delivered)) : t('syncNever')));
            sync.find('[data-line="way"]').text(waitingSync > 0 ? t('onTheWay', number(waitingSync)) : t('upToDate'));
            setLine(sync.find('[data-line="notsent"]'), now.quarantined > 0, t('notSent', number(now.quarantined)));
            sync.find('[data-foot]').text(t('connEnv', env) + ' · ' + (now.key_checked ? t('keyOk') : t('keyNo')));

            notif.attr('data-level', order.failed > 0 ? 'warn' : 'ok');
            notif.find('[data-main]').text(t('sentN', number(order.sent)));
            setLine(notif.find('[data-line="waiting"]'), now.messages.notifications > 0, t('waitingN', number(now.messages.notifications)));
            setLine(notif.find('[data-line="failed"]'), order.failed > 0, t('failedN', number(order.failed)));

            cart.attr('data-level', carts.failed > 0 ? 'warn' : 'ok');
            cart.find('[data-main]').text(t('reminders', number(carts.sent)));
            cart.find('[data-line="clicks"]').text(t('clicks', number(totals.cart_links)));
            setLine(cart.find('[data-line="waiting"]'), now.messages.carts > 0, t('waitingN', number(now.messages.carts)));
        }

        /** The four plain-language tiles of the period. */
        function renderTiles(totals) {
            var synced = totals.delivered + totals.simulated,
                sent = totals.messages_sent + totals.messages_simulated,
                attention = totals.quarantined + totals.messages_failed;

            tile('updates', number(totals.captured), totals.lost ? t('lostSub', number(totals.lost)) : '',
                totals.lost ? 'bad' : '');
            tile('synced', number(synced), totals.success_rate === null ? '' : pct(totals.success_rate) + ' ' + t('successRate'),
                totals.success_rate === null ? '' : (totals.success_rate >= 0.98 ? 'ok' : (totals.success_rate >= 0.8 ? 'warn' : 'bad')));
            tile('messages', number(sent), totals.messages_failed ? t('failedN', number(totals.messages_failed)) : '');
            tile('attention', number(attention), '', attention ? (totals.quarantined ? 'bad' : 'warn') : 'ok');
        }

        /* Technical details (inside the folded block). */

        function renderTechNow(now) {
            var queue = now.queue,
                circuit = now.circuit;

            if (queue === null) {
                tile('queue', t('rabbit'), t('rabbitDetail'));
            } else {
                tile(
                    'queue',
                    number(queue.waiting),
                    queue.waiting ? t('lanes', number(queue.realtime), number(queue.bulk)) + ' · '
                        + t('oldest', duration(queue.oldest_seconds || 0)) : t('nothingWaiting'),
                    queue.stalled ? 'bad' : (queue.waiting ? '' : 'ok')
                );
            }
            tile(
                'held',
                number(now.held.count),
                now.held.count ? t('oldest', duration(now.held.oldest_seconds || 0)) : t('nothingWaiting'),
                now.held.count ? 'warn' : 'ok'
            );
            tile('quarantine', number(now.quarantined), '', now.quarantined ? 'bad' : 'ok');
            root.find('[data-role="quarantine-form"]').prop('hidden', !now.quarantined);
            tile(
                'circuit',
                circuit.status === 'closed' ? t('circuitClosed')
                    : (circuit.status === 'half_open' ? t('circuitHalfOpen') : t('circuitOpen', duration(circuit.open_seconds))),
                '',
                circuit.status === 'closed' ? 'ok' : (circuit.status === 'half_open' ? 'warn' : 'bad')
            );
        }

        function renderTechTotals(totals) {
            tile('send', totals.send_ms_avg === null ? '—' : number(totals.send_ms_avg) + ' ms',
                totals.send_ms_max === null ? '' : t('max', number(totals.send_ms_max) + ' ms'));
            tile('lag', totals.lag_avg === null ? '—' : duration(totals.lag_avg),
                totals.lag_max === null ? '' : t('lagDetail', duration(totals.lag_max)));
        }

        /* Value for the business: what Centraliza recovered. */

        function renderValue(report) {
            var v = report.value,
                rec = v.recovered,
                f = v.funnel,
                totals = report.window.totals,
                reach = totals.messages_sent + totals.messages_simulated,
                rate = f.reminded > 0 ? Math.min(1, f.recovered / f.reminded) : null;

            moneyFull = new Intl.NumberFormat(locale, {style: 'currency', currency: v.currency, maximumFractionDigits: 0});
            moneyCompact = new Intl.NumberFormat(locale, {style: 'currency', currency: v.currency, notation: 'compact', maximumFractionDigits: 1});

            tile('revenue', moneyFull.format(rec.total_revenue), '', rec.total_revenue > 0 ? 'ok' : '');
            tile('recovered_orders', number(rec.total_orders));
            tile('recovery_rate', rate === null ? '—' : percentFormat.format(rate), t('ofReminded'));
            tile('reach', number(reach), t('messagesSub'));

            sparkline(root.find('[data-spark="revenue"]'), rec.revenue, COLORS.good);
            sparkline(root.find('[data-spark="orders"]'), rec.orders, COLORS.primary);
            sparkline(root.find('[data-spark="reach"]'), report.window.series.messages_sent, COLORS.primary);

            renderFunnel(f);
            renderValueChart(v);
        }

        function renderFunnel(f) {
            var stages = [
                    ['abandoned', t('fAbandoned')],
                    ['reminded', t('fReminded')],
                    ['clicked', t('fClicked')],
                    ['recovered', t('fRecovered')]
                ],
                max = Math.max(f.abandoned, f.reminded, f.clicked, f.recovered, 1),
                body = root.find('[data-role="funnel"]').empty(),
                prev = null;

            $.each(stages, function (i, stage) {
                var value = f[stage[0]],
                    li = $('<li class="cz-funnel-stage"/>');

                li.append($('<div class="cz-funnel-head"/>')
                    .append($('<span class="cz-funnel-name"/>').text(stage[1]))
                    .append($('<span class="cz-funnel-count"/>').text(number(value))));
                li.append($('<div class="cz-funnel-track"/>')
                    .append($('<div class="cz-funnel-fill"/>').css('width', Math.max(2, Math.round(value / max * 100)) + '%')));
                if (prev !== null) {
                    li.append($('<div class="cz-funnel-conv"/>')
                        .text(t('convFromPrev', percentFormat.format(prev > 0 ? value / prev : 0))));
                }
                body.append(li);
                prev = value;
            });
        }

        function renderValueChart(value) {
            var current = charts.value,
                step = value.labels.length > 1 ? value.labels[1] - value.labels[0] : 3600,
                format = dateFormat(step),
                full = dateFormat(Math.min(step, 3600)),
                empty = true;

            current.data.labels = $.map(value.labels, function (at) {
                return format.format(new Date(at * 1000));
            });
            current.$titles = $.map(value.labels, function (at) {
                return step >= 86400
                    ? format.format(new Date(at * 1000))
                    : full.format(new Date(at * 1000)) + ' – ' + full.format(new Date((at + step) * 1000));
            });
            current.data.datasets[0].data = value.recovered.revenue;
            $.each(value.recovered.revenue, function (i, amount) {
                if (amount) {
                    empty = false;
                }
            });
            current.update('none');
            root.find('[data-empty="value"]').prop('hidden', !empty);
        }

        function renderTypes(rows) {
            var body = root.find('[data-role="types"]').empty();

            if (!rows.length) {
                body.append($('<tr/>').append(cell(t('noData')).attr('colspan', 6)));

                return;
            }
            $.each(rows, function (i, row) {
                var message = row.channel === 'message',
                    inCount = message ? null : row.captured,
                    out = message ? row.messages_sent + row.messages_simulated : row.delivered + row.simulated,
                    failed = message ? row.messages_failed : row.retry + row.quarantined,
                    rate = row.success_rate,
                    rateCell = $('<td/>');

                if (rate !== null) {
                    rateCell.append(
                        $('<span class="cz-bar"/>').append($('<span/>').css({
                            width: Math.round(rate * 100) + '%',
                            background: rate >= 0.98 ? COLORS.good : (rate >= 0.8 ? COLORS.warn : COLORS.bad)
                        }))
                    ).append(document.createTextNode(percentFormat.format(rate)));
                } else {
                    rateCell.text('—');
                }
                body.append($('<tr/>')
                    .append(cell(typeName(row)))
                    .append(cell(inCount === null ? '—' : number(inCount), 'cz-num'))
                    .append(cell(number(out), 'cz-num'))
                    .append(cell(number(failed), 'cz-num'))
                    .append(rateCell)
                    .append(cell(row.send_ms_avg === null ? '—' : number(row.send_ms_avg), 'cz-num')));
            });
        }

        function renderCron(jobs, now) {
            var body = root.find('[data-role="cron"]').empty();

            $.each(jobs, function (i, job) {
                var age = job.last_run === null ? null : now - job.last_run,
                    late = age !== null && job.interval <= 60 && age > 600,
                    level = 'ok',
                    text = t('cronSuccess'),
                    status = $('<span class="cz-chip"/>');

                if (job.last_run === null) {
                    level = job.interval <= 60 ? 'bad' : 'off';
                    text = t('cronNever');
                } else if (late) {
                    level = 'bad';
                    text = t('cronLate');
                } else if (job.status === 'error') {
                    level = 'bad';
                    text = t('cronError');
                } else if (job.status === 'running') {
                    text = t('cronRunning');
                }
                status.attr('data-level', level).text(text);
                if (job.message) {
                    status.attr('title', job.message);
                }
                body.append($('<tr/>')
                    .append(cell(job.label))
                    .append(cell(job.last_run === null ? '—' : ago(job.last_run, true)))
                    .append($('<td/>').append(status)));
            });
        }

        function renderProblems(problems) {
            var body = root.find('[data-role="problems"]').empty();

            if (!problems.length) {
                body.append($('<tr/>').append(cell(t('noProblems')).attr('colspan', 6)));

                return;
            }
            $.each(problems, function (i, problem) {
                body.append($('<tr/>')
                    .append(cell(stamp(problem.at)))
                    .append(cell(t(problem.source)))
                    .append(cell(problem.type))
                    .append(cell(problem.outcome))
                    .append(cell(problem.http_status === null ? '—' : String(problem.http_status), 'cz-num'))
                    .append($('<td/>').append($('<div class="cz-detail"/>').text(problem.detail).attr('title', problem.detail))));
            });
        }

        /* Charts */

        function bars(label, color, stack) {
            return {
                type: 'bar',
                label: label,
                data: [],
                backgroundColor: color,
                borderColor: COLORS.surface,
                borderWidth: {top: 2, right: 0, bottom: 0, left: 0},
                borderSkipped: false,
                borderRadius: 2,
                maxBarThickness: 24,
                stack: stack || 'out',
                order: 2
            };
        }

        function line(label, color, dashed) {
            return {
                type: 'line',
                label: label,
                data: [],
                borderColor: color,
                backgroundColor: color,
                borderWidth: 2,
                borderDash: dashed ? [6, 4] : [],
                pointRadius: 0,
                pointHoverRadius: 4,
                pointHitRadius: 8,
                tension: 0.25,
                spanGaps: true,
                stack: label,
                order: 1
            };
        }

        function area(label, color) {
            return {
                type: 'line',
                label: label,
                data: [],
                borderColor: color,
                backgroundColor: color + '1a',
                borderWidth: 2,
                fill: true,
                pointRadius: 0,
                pointHoverRadius: 4,
                pointHitRadius: 8,
                tension: 0.25,
                spanGaps: true
            };
        }

        function chart(name, datasets, stacked, moneyAxis) {
            var canvas = root.find('[data-chart="' + name + '"]').get(0);

            charts[name] = new Chart(canvas, {
                data: {labels: [], datasets: datasets},
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    animation: false,
                    interaction: {mode: 'index', intersect: false},
                    plugins: {
                        legend: {
                            position: 'top',
                            align: 'start',
                            labels: {usePointStyle: true, pointStyle: 'rectRounded', boxWidth: 10, boxHeight: 10, color: COLORS.axis}
                        },
                        tooltip: {
                            callbacks: {
                                title: function (items) {
                                    return items.length ? charts[name].$titles[items[0].dataIndex] : '';
                                },
                                label: function (item) {
                                    return ' ' + item.dataset.label + ': '
                                        + (item.raw === null ? '—' : (moneyAxis ? moneyFull.format(item.raw) : number(item.raw)));
                                }
                            }
                        }
                    },
                    scales: {
                        x: {
                            stacked: stacked,
                            grid: {display: false},
                            border: {color: '#c3c2b7'},
                            ticks: {color: COLORS.axis, maxRotation: 0, autoSkip: true, maxTicksLimit: 8}
                        },
                        y: {
                            stacked: stacked,
                            beginAtZero: true,
                            grid: {color: COLORS.grid},
                            border: {display: false},
                            ticks: {
                                color: COLORS.axis,
                                precision: 0,
                                callback: moneyAxis ? function (val) { return moneyCompact.format(val); } : undefined
                            }
                        }
                    }
                }
            });
            charts[name].$titles = [];
        }

        function setChart(name, period, keys) {
            var current = charts[name],
                format = dateFormat(period.step),
                full = dateFormat(Math.min(period.step, 3600)),
                empty = true;

            current.data.labels = $.map(period.labels, function (at) {
                return format.format(new Date(at * 1000));
            });
            current.$titles = $.map(period.labels, function (at) {
                return period.step >= 86400
                    ? format.format(new Date(at * 1000))
                    : full.format(new Date(at * 1000)) + ' – ' + full.format(new Date((at + period.step) * 1000));
            });
            $.each(keys, function (i, key) {
                var data = $.isArray(key) ? sum(period.series, key) : period.series[key];

                current.data.datasets[i].data = data;
                $.each(data, function (j, value) {
                    if (value) {
                        empty = false;
                    }
                });
            });
            current.update('none');
            root.find('[data-empty="' + name + '"]').prop('hidden', !empty);
        }

        function sum(series, keys) {
            return $.map(series[keys[0]], function (value, index) {
                var total = 0;

                $.each(keys, function (i, key) {
                    total += series[key][index] || 0;
                });

                return total;
            });
        }

        function buildCharts() {
            chart('value', [area(t('seriesRevenue'), COLORS.good)], false, true);
            chart('inbound', [
                bars(t('callbacks'), COLORS.primary, 'callbacks'),
                bars(t('cartLinks'), COLORS.secondary, 'cart_links')
            ], false);
            chart('latency', [
                line(t('sendAvg'), COLORS.primary),
                line(t('sendMax'), COLORS.secondary, true)
            ], false);
        }

        function renderPeriod(period) {
            setChart('inbound', period, ['callbacks', 'cart_links']);
            setChart('latency', period, ['send_ms_avg', 'send_ms_max']);
            renderTypes(period.by_type);
        }

        function render(report) {
            lastReport = report;
            receivedAt = Date.now();
            renderVerdict(report.status);
            renderCards(report);
            renderTiles(report.window.totals);
            renderValue(report);
            renderTechNow(report.now);
            renderTechTotals(report.window.totals);
            renderPeriod(report.window);
            renderCron(report.cron, report.generated_at);
            renderProblems(report.problems);
            showState();
        }

        /* Polling */

        function interval() {
            return ((config.intervals && config.intervals[range]) || 10) * 1000;
        }

        function schedule(delay) {
            clearTimeout(timer);
            timer = setTimeout(poll, delay);
        }

        function setState(next) {
            state = next;
            showState();
        }

        function showState() {
            var live = root.find('[data-role="live"]'),
                text = root.find('[data-role="live-text"]'),
                button = root.find('[data-role="pause"]');

            live.attr('data-state', state);
            button.prop('hidden', state === 'expired');
            button.find('span').text(state === 'paused' || state === 'idle' ? t('resume') : t('pause'));
            if (state === 'live') {
                text.text(t('live') + (receivedAt ? ' · ' + t('updated', duration((Date.now() - receivedAt) / 1000)) : ''));
            } else {
                text.text(t(state));
            }
        }

        function poll() {
            if (state === 'paused' || state === 'idle' || state === 'expired') {
                return;
            }
            if (document.hidden) {
                // Picked up again by visibilitychange.
                return;
            }
            if (Date.now() - lastInteraction > (config.idleMinutes || 30) * 60000) {
                setState('idle');

                return;
            }
            if (request) {
                request.abort();
            }
            request = $.ajax({
                url: config.url,
                type: 'GET',
                data: {range: range},
                dataType: 'json',
                cache: false,
                global: false
            }).done(function (report) {
                if (report && report.ajaxExpired) {
                    setState('expired');

                    return;
                }
                failures = 0;
                state = 'live';
                render(report);
            }).fail(function (xhr, status) {
                if (status === 'abort') {
                    return;
                }
                failures++;
                setState('retrying');
            }).always(function (data, status) {
                request = null;
                if (status === 'abort' || state === 'expired' || state === 'idle' || state === 'paused') {
                    return;
                }
                // After a failure, wait longer each time, up to a minute.
                schedule(failures ? Math.min(60000, interval() * Math.pow(2, failures - 1)) : interval());
            });
        }

        function setRange(next) {
            range = next;
            root.find('[data-range]').attr('aria-pressed', 'false')
                .filter('[data-range="' + next + '"]').attr('aria-pressed', 'true');
            try {
                window.localStorage.setItem(STORAGE_KEY, next);
            } catch (e) {
                // Only a convenience.
            }
        }

        root.on('click', '[data-range]', function () {
            setRange($(this).attr('data-range'));
            if (state === 'idle') {
                state = 'live';
            }
            lastInteraction = Date.now();
            if (state !== 'paused' && state !== 'expired') {
                poll();
            }
        });
        root.on('click', '[data-role="pause"]', function () {
            lastInteraction = Date.now();
            if (state === 'paused' || state === 'idle') {
                setState('live');
                poll();
            } else {
                clearTimeout(timer);
                if (request) {
                    request.abort();
                }
                setState('paused');
            }
        });
        $(document).on('mousemove keydown scroll click touchstart', function () {
            lastInteraction = Date.now();
        });
        document.addEventListener('visibilitychange', function () {
            if (!document.hidden && state !== 'paused' && state !== 'idle' && state !== 'expired') {
                poll();
            }
        });
        // The technical charts are built inside a closed <details>, with no size; size them when it opens.
        root.find('details.cz-tech').on('toggle', function () {
            if (this.open) {
                $.each(['inbound', 'latency'], function (i, name) {
                    if (charts[name]) {
                        charts[name].resize();
                    }
                });
            }
        });

        buildCharts();
        if (config.initial) {
            render(config.initial);
        }
        try {
            if (window.localStorage.getItem(STORAGE_KEY) && config.ranges.indexOf(window.localStorage.getItem(STORAGE_KEY)) !== -1) {
                setRange(window.localStorage.getItem(STORAGE_KEY));
            }
        } catch (e) {
            // Only a convenience.
        }
        if (range !== config.range || !config.initial) {
            poll();
        } else {
            schedule(interval());
        }
        // "updated N s ago" and the ages on the cards and tiles move on between polls.
        setInterval(function () {
            if (state === 'live' && lastReport) {
                showState();
                renderCards(lastReport);
                renderTechNow(lastReport.now);
            }
        }, 1000);
    };
});
