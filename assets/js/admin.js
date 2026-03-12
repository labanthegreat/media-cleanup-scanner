/**
 * Media Cleanup Scanner – Admin JavaScript (Upgraded)
 *
 * @package MediaCleanupScanner
 */

/* global jQuery, mcsData */
(function ($) {
	'use strict';

	/**
	 * State management.
	 */
	const state = {
		unusedItems: [],
		unregisteredItems: [],
		duplicateGroups: [],
		optimizationResults: [],
		scanning: false,
		optimizing: false,
		modalCallback: null,
		currentView: 'grid',
		totalOptSaved: 0,
		statsData: null,
		actionInProgress: {},
		undoTimer: null,
		undoDeletedItems: [],
		undoDeletedIds: [],
		lastShiftIndex: -1,
		scanStartTime: null,
		scanItemsProcessed: 0,
	};

	// ==================================================================
	// Utilities
	// ==================================================================

	function formatBytes(bytes) {
		if (bytes === 0) return '0 B';
		if (bytes < 0) return '-' + formatBytes(Math.abs(bytes));
		var k = 1024;
		var sizes = ['B', 'KB', 'MB', 'GB'];
		var i = Math.floor(Math.log(bytes) / Math.log(k));
		return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
	}

	function ajax(action, data) {
		return $.post(mcsData.ajaxUrl, $.extend({
			action: action,
			nonce: mcsData.nonce,
		}, data || {}));
	}

	/**
	 * Toast notification system with icons and progress countdown.
	 */
	function showToast(message, type, duration) {
		type = type || 'success';
		duration = duration || 6000;

		var iconMap = {
			success: 'dashicons-yes-alt',
			error: 'dashicons-dismiss',
			warning: 'dashicons-warning',
			info: 'dashicons-info',
		};
		var icon = iconMap[type] || iconMap.info;

		var $container = $('#mcs-notices');
		var id = 'mcs-toast-' + Date.now();
		var html = '<div class="mcs-toast mcs-toast-' + type + '" id="' + id + '">' +
			'<div class="mcs-toast-icon"><span class="dashicons ' + icon + '"></span></div>' +
			'<div class="mcs-toast-body">' + message + '</div>' +
			'<div class="mcs-toast-progress" style="width:100%;"></div>' +
			'</div>';
		$container.prepend(html);

		var $toast = $('#' + id);
		var $progress = $toast.find('.mcs-toast-progress');
		var startTime = Date.now();

		// Animate the progress bar countdown
		var progressInterval = setInterval(function () {
			var elapsed = Date.now() - startTime;
			var remaining = Math.max(0, 1 - elapsed / duration);
			$progress.css('width', (remaining * 100) + '%');
			if (remaining <= 0) clearInterval(progressInterval);
		}, 50);

		setTimeout(function () {
			clearInterval(progressInterval);
			$toast.addClass('mcs-toast-out');
			setTimeout(function () { $toast.remove(); }, 300);
		}, duration);

		return id;
	}

	// Keep showNotice as alias for backward compat
	function showNotice(message, type) {
		showToast(message, type);
	}

	/**
	 * Custom confirmation modal (replaces window.confirm).
	 */
	function showModal(message, onConfirm, options) {
		options = options || {};
		var title = options.title || mcsData.i18n.confirmTitle;
		var confirmText = options.confirmText || mcsData.i18n.confirm;
		var iconType = options.danger ? 'danger' : 'warning';
		var iconName = options.danger ? 'dashicons-warning' : 'dashicons-info';

		var $modal = $('#mcs-modal');
		$('#mcs-modal-title').text(title);
		$('#mcs-modal-message').text(message);

		// Set icon
		var $iconWrap = $modal.find('.mcs-modal-icon');
		if ($iconWrap.length) {
			$iconWrap.attr('class', 'mcs-modal-icon mcs-icon-' + iconType);
			$iconWrap.find('.dashicons').attr('class', 'dashicons ' + iconName);
		}

		// Set button style
		var $confirm = $('#mcs-modal-confirm');
		if (options.danger) {
			$confirm.removeClass('button-primary').addClass('button-link-delete').text(confirmText);
		} else {
			$confirm.removeClass('button-link-delete').addClass('button-primary').text(confirmText);
		}

		$modal.removeClass('mcs-hidden');
		state.modalCallback = onConfirm;

		// Focus the cancel button for safety
		setTimeout(function () {
			$('#mcs-modal-cancel').focus();
		}, 100);
	}

	function hideModal() {
		$('#mcs-modal').addClass('mcs-hidden');
		state.modalCallback = null;
	}

	function updateProgress(el, scanned, total) {
		var pct = total > 0 ? Math.round((scanned / total) * 100) : 0;
		$(el).show();
		$(el).find('.mcs-progress-bar').css('width', pct + '%');

		// Calculate ETA
		var etaText = '';
		if (state.scanStartTime && scanned > 0) {
			var elapsed = (Date.now() - state.scanStartTime) / 1000;
			var rate = scanned / elapsed;
			var remaining = total - scanned;
			if (rate > 0) {
				var etaSeconds = Math.round(remaining / rate);
				if (etaSeconds > 60) {
					etaText = ' \u2022 ~' + mcsData.i18n.minutesRemaining.replace('%s', Math.round(etaSeconds / 60));
				} else if (etaSeconds > 0) {
					etaText = ' \u2022 ~' + mcsData.i18n.secondsRemaining.replace('%s', etaSeconds);
				}
			}
		}

		$(el).find('.mcs-progress-text').text(scanned + ' / ' + total + ' (' + pct + '%)' + etaText);
	}

	function escHtml(str) {
		if (!str) return '';
		var div = document.createElement('div');
		div.appendChild(document.createTextNode(str));
		return div.innerHTML;
	}

	function escAttr(str) {
		if (!str) return '';
		return str.replace(/&/g, '&amp;').replace(/"/g, '&quot;')
			.replace(/'/g, '&#39;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
	}

	function getSelected(selector) {
		var vals = [];
		$(selector + ':checked').each(function () {
			vals.push($(this).val());
		});
		return vals;
	}

	/**
	 * Get file type category for badge styling.
	 */
	function getTypeCategory(mime) {
		if (!mime) return 'other';
		if (mime.indexOf('image') === 0) return 'image';
		if (mime.indexOf('video') === 0) return 'video';
		if (mime.indexOf('audio') === 0) return 'audio';
		if (mime.indexOf('application/pdf') === 0 || mime.indexOf('document') !== -1 ||
			mime.indexOf('text') === 0 || mime.indexOf('spreadsheet') !== -1) return 'document';
		return 'other';
	}

	/**
	 * Get size category for badge styling.
	 */
	function getSizeCategory(bytes) {
		if (bytes > 5 * 1024 * 1024) return 'large'; // > 5MB
		if (bytes > 1 * 1024 * 1024) return 'medium'; // > 1MB
		return '';
	}

	/**
	 * Add loading spinner to a button, prevent double-submission.
	 */
	function setButtonLoading($btn, loading, originalHtml) {
		var key = $btn.attr('id') || $btn.text();
		if (loading) {
			if (state.actionInProgress[key]) return false; // already in progress
			state.actionInProgress[key] = true;
			$btn.data('mcs-original-html', $btn.html());
			$btn.addClass('mcs-btn-loading').prop('disabled', true);
			$btn.prepend('<span class="mcs-spinner mcs-spinner-sm"></span>');
		} else {
			state.actionInProgress[key] = false;
			var orig = originalHtml || $btn.data('mcs-original-html');
			if (orig) $btn.html(orig);
			$btn.removeClass('mcs-btn-loading').prop('disabled', false);
		}
		return true;
	}

	/**
	 * Update selected items count badge.
	 */
	function updateSelectedCount() {
		var count = $('.mcs-unused-cb:checked').length;
		var $badge = $('#mcs-selected-count');
		if (count > 0) {
			$badge.text(mcsData.i18n.nSelected.replace('%s', count)).removeClass('mcs-hidden');
		} else {
			$badge.addClass('mcs-hidden');
		}
	}

	/**
	 * Animate a number counting up.
	 */
	function animateCounter($el, targetValue, prefix, suffix, duration) {
		prefix = prefix || '';
		suffix = suffix || '';
		duration = duration || 800;
		var startValue = 0;
		var startTime = performance.now();

		function tick(now) {
			var elapsed = now - startTime;
			var progress = Math.min(1, elapsed / duration);
			// Ease out cubic
			var ease = 1 - Math.pow(1 - progress, 3);
			var current = Math.round(startValue + (targetValue - startValue) * ease);
			$el.text(prefix + current.toLocaleString() + suffix);
			if (progress < 1) {
				requestAnimationFrame(tick);
			}
		}

		$el.addClass('mcs-stat-animated');
		requestAnimationFrame(tick);
	}

	/**
	 * Show skeleton loading placeholders in the grid.
	 */
	function showSkeletonGrid($container, count) {
		count = count || 8;
		$container.empty();
		for (var i = 0; i < count; i++) {
			$container.append(
				'<div class="mcs-skeleton-card">' +
				'<div class="mcs-skeleton-thumb"></div>' +
				'<div class="mcs-skeleton-line"></div>' +
				'<div class="mcs-skeleton-line mcs-skeleton-short"></div>' +
				'</div>'
			);
		}
	}

	// ==================================================================
	// Charts (simple canvas-based, no external dependencies)
	// ==================================================================

	/**
	 * Draw an animated donut chart.
	 */
	function drawDonutChart(canvasId, data, centerText) {
		var canvas = document.getElementById(canvasId);
		if (!canvas || !canvas.getContext) return;

		var ctx = canvas.getContext('2d');
		var dpr = window.devicePixelRatio || 1;
		var size = 200;
		canvas.width = size * dpr;
		canvas.height = size * dpr;
		canvas.style.width = size + 'px';
		canvas.style.height = size + 'px';
		ctx.scale(dpr, dpr);

		var centerX = size / 2;
		var centerY = size / 2;
		var outerRadius = size / 2 - 8;
		var innerRadius = outerRadius * 0.65;

		var total = data.reduce(function (sum, d) { return sum + d.value; }, 0);
		if (total === 0) return;

		var colors = [
			'#4f46e5', '#7c3aed', '#ec4899', '#f59e0b', '#059669',
			'#06b6d4', '#8b5cf6', '#ef4444', '#10b981', '#f97316'
		];

		var targetAngles = [];
		var startAngle = -Math.PI / 2;
		data.forEach(function (item) {
			var sliceAngle = (item.value / total) * 2 * Math.PI;
			targetAngles.push({ start: startAngle, end: startAngle + sliceAngle });
			startAngle += sliceAngle;
		});

		var animDuration = 800;
		var animStart = performance.now();

		function animateDonut(now) {
			var elapsed = now - animStart;
			var t = Math.min(1, elapsed / animDuration);
			var ease = 1 - Math.pow(1 - t, 3);

			ctx.clearRect(0, 0, size, size);
			var currentEndAngle = -Math.PI / 2 + ease * 2 * Math.PI;

			data.forEach(function (item, i) {
				var color = colors[i % colors.length];
				var sliceStart = targetAngles[i].start;
				var sliceEnd = targetAngles[i].end;

				if (sliceStart >= currentEndAngle) return;
				var drawEnd = Math.min(sliceEnd, currentEndAngle);

				ctx.beginPath();
				ctx.arc(centerX, centerY, outerRadius, sliceStart, drawEnd);
				ctx.arc(centerX, centerY, innerRadius, drawEnd, sliceStart, true);
				ctx.closePath();
				ctx.fillStyle = color;
				ctx.fill();
			});

			if (t < 1) {
				requestAnimationFrame(animateDonut);
			}
		}

		requestAnimationFrame(animateDonut);
		return colors;
	}

	function drawPieChart(canvasId, legendId, data) {
		var canvas = document.getElementById(canvasId);
		if (!canvas || !canvas.getContext) return;

		$('#' + canvasId + '-placeholder').addClass('mcs-chart-loaded');

		var ctx = canvas.getContext('2d');
		var width = canvas.width;
		var height = canvas.height;
		var centerX = width / 2;
		var centerY = height / 2;
		var radius = Math.min(width, height) / 2 - 20;

		var total = data.reduce(function (sum, d) { return sum + d.value; }, 0);
		if (total === 0) return;

		var colors = [
			'#4f46e5', '#7c3aed', '#ec4899', '#f59e0b', '#059669',
			'#06b6d4', '#8b5cf6', '#ef4444', '#10b981', '#f97316',
			'#3b82f6', '#14b8a6', '#a855f7', '#f43f5e', '#84cc16'
		];

		ctx.clearRect(0, 0, width, height);

		// Animate pie chart drawing
		var targetAngles = [];
		var startAngle = -Math.PI / 2;
		data.forEach(function (item) {
			var sliceAngle = (item.value / total) * 2 * Math.PI;
			targetAngles.push({ start: startAngle, end: startAngle + sliceAngle });
			startAngle += sliceAngle;
		});

		var animDuration = 800;
		var animStart = performance.now();

		function animatePie(now) {
			var elapsed = now - animStart;
			var t = Math.min(1, elapsed / animDuration);
			var ease = 1 - Math.pow(1 - t, 3);

			ctx.clearRect(0, 0, width, height);
			var currentEndAngle = -Math.PI / 2 + ease * 2 * Math.PI;

			data.forEach(function (item, i) {
				var color = colors[i % colors.length];
				var sliceStart = targetAngles[i].start;
				var sliceEnd = targetAngles[i].end;

				if (sliceStart >= currentEndAngle) return;
				var drawEnd = Math.min(sliceEnd, currentEndAngle);

				ctx.beginPath();
				ctx.moveTo(centerX, centerY);
				ctx.arc(centerX, centerY, radius, sliceStart, drawEnd);
				ctx.fillStyle = color;
				ctx.fill();
			});

			if (t < 1) {
				requestAnimationFrame(animatePie);
			}
		}

		requestAnimationFrame(animatePie);

		// Build legend with pill-style items
		var legendHtml = '';
		data.forEach(function (item, i) {
			var color = colors[i % colors.length];
			var pct = Math.round((item.value / total) * 100);
			legendHtml += '<span class="mcs-chart-legend-item">' +
				'<span class="mcs-chart-legend-color" style="background:' + color + '"></span>' +
				escHtml(item.label) + ' (' + pct + '%)' +
				'</span>';
		});

		if (legendId) {
			$('#' + legendId).html(legendHtml);
		}
	}

	function drawBarChart(canvasId, labels, values) {
		var canvas = document.getElementById(canvasId);
		if (!canvas || !canvas.getContext) return;

		$('#' + canvasId + '-placeholder').addClass('mcs-chart-loaded');

		var ctx = canvas.getContext('2d');
		var width = canvas.width;
		var height = canvas.height;
		var padding = { top: 20, right: 20, bottom: 50, left: 50 };
		var chartW = width - padding.left - padding.right;
		var chartH = height - padding.top - padding.bottom;

		ctx.clearRect(0, 0, width, height);

		if (values.length === 0) return;

		var maxVal = Math.max.apply(null, values) || 1;
		var barWidth = chartW / values.length * 0.7;
		var gap = chartW / values.length * 0.3;

		var animDuration = 800;
		var animStart = performance.now();

		function animateBars(now) {
			var elapsed = now - animStart;
			var t = Math.min(1, elapsed / animDuration);
			var ease = 1 - Math.pow(1 - t, 3);

			ctx.clearRect(0, 0, width, height);

			// Y-axis lines
			ctx.strokeStyle = '#e2e8f0';
			ctx.lineWidth = 1;
			for (var i = 0; i <= 4; i++) {
				var y = padding.top + chartH - (chartH * i / 4);
				ctx.beginPath();
				ctx.moveTo(padding.left, y);
				ctx.lineTo(width - padding.right, y);
				ctx.stroke();

				ctx.fillStyle = '#94a3b8';
				ctx.font = '11px -apple-system, BlinkMacSystemFont, "Inter", sans-serif';
				ctx.textAlign = 'right';
				ctx.fillText(Math.round(maxVal * i / 4), padding.left - 8, y + 4);
			}

			// Bars with gradient
			values.forEach(function (val, idx) {
				var barH = (val / maxVal) * chartH * ease;
				var x = padding.left + idx * (barWidth + gap) + gap / 2;
				var y = padding.top + chartH - barH;

				var grad = ctx.createLinearGradient(x, y, x, padding.top + chartH);
				grad.addColorStop(0, '#4f46e5');
				grad.addColorStop(1, '#7c3aed');
				ctx.fillStyle = grad;
				ctx.beginPath();
				if (ctx.roundRect) {
					ctx.roundRect(x, y, barWidth, barH, [4, 4, 0, 0]);
				} else {
					ctx.rect(x, y, barWidth, barH);
				}
				ctx.fill();

				// Labels
				ctx.fillStyle = '#94a3b8';
				ctx.font = '10px -apple-system, BlinkMacSystemFont, "Inter", sans-serif';
				ctx.textAlign = 'center';
				ctx.save();
				ctx.translate(x + barWidth / 2, padding.top + chartH + 14);
				ctx.rotate(-0.5);
				ctx.fillText(labels[idx] || '', 0, 0);
				ctx.restore();
			});

			if (t < 1) {
				requestAnimationFrame(animateBars);
			}
		}

		requestAnimationFrame(animateBars);
	}

	/**
	 * Draw an animated pie chart for storage breakdown in the dashboard.
	 */
	function renderStorageDonut(data) {
		var $container = $('#mcs-donut-chart-container');
		if (!$container.length || !data) return;

		var chartData = [];
		if (data.type_sizes) {
			$.each(data.type_sizes, function (type, size) {
				if (size > 0) {
					chartData.push({ label: type, value: size });
				}
			});
		} else if (data.type_breakdown) {
			$.each(data.type_breakdown, function (mime, count) {
				chartData.push({ label: mime, value: count });
			});
		}

		if (chartData.length === 0) return;

		var colors = drawDonutChart('mcs-donut-canvas', chartData);
		if (!colors) return;

		// Render legend
		var $legend = $('#mcs-donut-legend');
		$legend.empty();
		var total = chartData.reduce(function (s, d) { return s + d.value; }, 0);
		chartData.forEach(function (item, i) {
			var pct = Math.round((item.value / total) * 100);
			$legend.append(
				'<div class="mcs-donut-legend-item">' +
				'<span class="mcs-donut-legend-color" style="background:' + colors[i % colors.length] + '"></span>' +
				'<span>' + escHtml(item.label) + '</span>' +
				'<span class="mcs-donut-legend-value">' + pct + '%</span>' +
				'</div>'
			);
		});
	}

	// ==================================================================
	// Dashboard & Stats
	// ==================================================================

	function loadStats() {
		ajax('mcs_get_stats').done(function (response) {
			if (!response.success) return;

			var d = response.data;
			state.statsData = d;

			// Animated stat counters
			animateCounter($('#mcs-stat-total'), d.total_attachments);
			$('#mcs-stat-disk').text(formatBytes(d.total_disk_usage));

			// Update page header storage summary
			$('#mcs-storage-total').text(formatBytes(d.total_disk_usage));

			// Update storage dashboard cards
			$('#mcs-dash-total-size').text(formatBytes(d.total_disk_usage));

			if (d.optimization) {
				$('#mcs-stat-optimized').text(formatBytes(d.optimization.total_saved));
				$('#mcs-storage-savings').text(formatBytes(d.optimization.total_saved));
			}

			// Draw type chart
			if (d.type_breakdown) {
				var typeData = [];
				$.each(d.type_breakdown, function (mime, count) {
					typeData.push({ label: mime, value: count });
				});
				if (typeData.length > 0) {
					drawPieChart('mcs-chart-types', 'mcs-chart-types-legend', typeData);
				}
			}

			// Draw monthly chart
			if (d.monthly_uploads) {
				var labels = [];
				var values = [];
				$.each(d.monthly_uploads, function (month, count) {
					labels.push(month);
					values.push(count);
				});
				if (labels.length > 0) {
					drawBarChart('mcs-chart-monthly', labels, values);
				}
			}

			// Render storage donut chart
			renderStorageDonut(d);
		});
	}

	/**
	 * Recalculate storage summary from current state.
	 */
	function recalculateStorage() {
		var recoverable = 0;
		$.each(state.unusedItems, function (i, item) {
			recoverable += item.filesize;
		});
		$('#mcs-stat-recoverable').text(formatBytes(recoverable));
		$('#mcs-storage-recoverable').text(formatBytes(recoverable));
		$('#mcs-dash-unused-size').text(formatBytes(recoverable));
		$('#mcs-stat-unused').text(state.unusedItems.length.toLocaleString());

		// Recalculate potential savings (unused + duplicates estimate)
		var dupSize = 0;
		$.each(state.duplicateGroups, function (i, group) {
			$.each(group.duplicates, function (j, dup) {
				dupSize += dup.filesize || 0;
			});
		});
		$('#mcs-dash-duplicates-size').text(formatBytes(dupSize));
		$('#mcs-dash-savings').text(formatBytes(recoverable + dupSize));
	}

	// ==================================================================
	// Main Tab Navigation
	// ==================================================================

	function switchMainTab(tab) {
		$('.mcs-main-tab').removeClass('active');
		$('.mcs-main-tab[data-main-tab="' + tab + '"]').addClass('active');
		$('.mcs-main-panel').removeClass('active');
		$('#mcs-panel-' + tab).addClass('active');

		// Load settings when switching to settings tab.
		if (tab === 'settings') {
			loadSettings();
		}
	}

	// ==================================================================
	// Unused Media
	// ==================================================================

	function renderUnusedGrid() {
		var $grid = $('#mcs-unused-grid');
		$grid.empty();

		if (state.unusedItems.length === 0) {
			$grid.html('<div class="mcs-empty-state"><span class="dashicons dashicons-yes-alt"></span>' + escHtml(mcsData.i18n.noUnusedFound) + '</div>');
			return;
		}

		$.each(state.unusedItems, function (i, item) {
			var thumbHtml;
			if (item.thumbnail && item.mime.indexOf('image') === 0) {
				thumbHtml = '<img src="' + escAttr(item.thumbnail) + '" alt="" loading="lazy" />';
			} else {
				thumbHtml = '<span class="mcs-file-icon dashicons dashicons-media-default"></span>';
			}

			var typeCategory = getTypeCategory(item.mime);
			var sizeCategory = getSizeCategory(item.filesize);
			var typeLabel = item.mime ? item.mime.split('/').pop().toUpperCase() : 'FILE';
			if (typeLabel.length > 6) typeLabel = typeLabel.substring(0, 6);

			var dimensionsHtml = '';
			if (item.width && item.height) {
				dimensionsHtml = '<span>' + item.width + ' x ' + item.height + '</span>';
			}

			var usageCountHtml = '';
			if (typeof item.usage_count !== 'undefined') {
				usageCountHtml = '<span>' + escHtml(mcsData.i18n.usedCount.replace('%s', item.usage_count)) + '</span>';
			}

			var html = '<div class="mcs-media-item" data-id="' + item.id + '" data-index="' + i + '">' +
				'<input type="checkbox" class="mcs-media-checkbox mcs-unused-cb" value="' + item.id + '" />' +
				'<div class="mcs-media-thumb" data-lightbox-url="' + escAttr(item.url) + '" data-lightbox-name="' + escAttr(item.filename) + '">' +
				thumbHtml +
				'<div class="mcs-thumb-overlay"><span class="dashicons dashicons-visibility"></span></div>' +
				'</div>' +
				'<div class="mcs-media-info">' +
				'<span class="mcs-filename">' + escHtml(item.filename) + '</span>' +
				'<div class="mcs-meta">' +
				'<span><span class="mcs-type-badge mcs-type-' + typeCategory + '">' + typeLabel + '</span> ' +
				'<span class="mcs-size-badge' + (sizeCategory ? ' mcs-size-' + sizeCategory : '') + '">' + formatBytes(item.filesize) + '</span></span>' +
				dimensionsHtml +
				'<span>' + escHtml(item.date.substring(0, 10)) + '</span>' +
				usageCountHtml +
				'</div></div>' +
				'<div class="mcs-media-actions">' +
				'<a href="#" class="mcs-view-usage" data-id="' + item.id + '">' + escHtml(mcsData.i18n.usage) + '</a>' +
				'<a href="#" class="mcs-action-ignore" data-id="' + item.id + '">' + escHtml(mcsData.i18n.ignore) + '</a>' +
				'</div></div>';

			$grid.append(html);
		});
	}

	function renderUnusedList() {
		var $list = $('#mcs-unused-list-view');
		$list.empty();

		if (state.unusedItems.length === 0) {
			$list.html('<div class="mcs-empty-state">' + escHtml(mcsData.i18n.noUnusedFoundShort) + '</div>');
			return;
		}

		$.each(state.unusedItems, function (i, item) {
			var thumbHtml;
			if (item.thumbnail && item.mime.indexOf('image') === 0) {
				thumbHtml = '<img src="' + escAttr(item.thumbnail) + '" alt="" loading="lazy" />';
			} else {
				thumbHtml = '<span class="dashicons dashicons-media-default" style="font-size:24px;color:#94a3b8;"></span>';
			}

			var typeCategory = getTypeCategory(item.mime);
			var typeLabel = item.mime ? item.mime.split('/').pop().toUpperCase() : 'FILE';
			if (typeLabel.length > 6) typeLabel = typeLabel.substring(0, 6);

			var html = '<div class="mcs-list-item" data-id="' + item.id + '" data-index="' + i + '">' +
				'<input type="checkbox" class="mcs-unused-cb" value="' + item.id + '" />' +
				'<div class="mcs-list-thumb" data-lightbox-url="' + escAttr(item.url) + '" data-lightbox-name="' + escAttr(item.filename) + '">' + thumbHtml + '</div>' +
				'<div class="mcs-list-info">' +
				'<div class="mcs-list-name">' + escHtml(item.filename) + '</div>' +
				'<div class="mcs-list-meta"><span class="mcs-type-badge mcs-type-' + typeCategory + '">' + typeLabel + '</span> &middot; ' + escHtml(item.date.substring(0, 10)) + '</div>' +
				'</div>' +
				'<div class="mcs-list-size">' + formatBytes(item.filesize) + '</div>' +
				'<div class="mcs-list-actions">' +
				'<a href="#" class="mcs-view-usage" data-id="' + item.id + '">' + escHtml(mcsData.i18n.usage) + '</a>' +
				'<a href="#" class="mcs-action-ignore" data-id="' + item.id + '">' + escHtml(mcsData.i18n.ignore) + '</a>' +
				'</div></div>';

			$list.append(html);
		});
	}

	function renderUnused() {
		if (state.currentView === 'grid') {
			renderUnusedGrid();
			$('#mcs-unused-grid').removeClass('mcs-hidden');
			$('#mcs-unused-list-view').addClass('mcs-hidden');
		} else {
			renderUnusedList();
			$('#mcs-unused-grid').addClass('mcs-hidden');
			$('#mcs-unused-list-view').removeClass('mcs-hidden');
		}
		updateSelectedCount();
	}

	function renderUnregisteredList() {
		var $list = $('#mcs-unregistered-list');
		$list.empty();

		if (state.unregisteredItems.length === 0) {
			$list.html('<div class="mcs-empty-state"><span class="dashicons dashicons-yes-alt"></span>' + escHtml(mcsData.i18n.noUnregisteredFound) + '</div>');
			return;
		}

		$.each(state.unregisteredItems, function (i, item) {
			var html = '<div class="mcs-file-row" data-path="' + escAttr(item.path) + '">' +
				'<input type="checkbox" class="mcs-unregistered-cb" value="' + escAttr(item.path) + '" />' +
				'<span class="mcs-file-name">' + escHtml(item.filename) + '</span>' +
				'<span class="mcs-file-size">' + formatBytes(item.filesize) + '</span>' +
				'<span class="mcs-file-date">' + escHtml(item.modified) + '</span>' +
				'</div>';
			$list.append(html);
		});
	}

	// ==================================================================
	// Scan Operations
	// ==================================================================

	function runUnusedScan() {
		if (state.scanning) return;
		state.scanning = true;
		state.unusedItems = [];
		state.scanStartTime = Date.now();
		state.scanItemsProcessed = 0;

		var $btn = $('#mcs-btn-scan');
		if (!setButtonLoading($btn, true)) return;
		$('#mcs-progress').removeClass('mcs-hidden');

		// Show skeleton loading in unused grid
		showSkeletonGrid($('#mcs-unused-grid'), 8);

		function scanBatch(offset) {
			ajax('mcs_scan_unused', { offset: offset, limit: 500 }).done(function (response) {
				if (!response.success) {
					showToast(mcsData.i18n.error, 'error');
					finishScan();
					return;
				}

				var d = response.data;
				state.unusedItems = state.unusedItems.concat(d.items);
				state.scanItemsProcessed = d.scanned;
				updateProgress('#mcs-progress', d.scanned, d.total);

				if (!d.done) {
					scanBatch(d.scanned);
				} else {
					finishScan();
				}
			}).fail(function () {
				showToast(mcsData.i18n.error, 'error');
				finishScan();
			});
		}

		function finishScan() {
			state.scanning = false;
			state.scanStartTime = null;
			setButtonLoading($btn, false, '<span class="dashicons dashicons-search"></span> ' + escHtml(mcsData.i18n.scanForUnusedMedia));

			animateBadge('#mcs-badge-unused', state.unusedItems.length);
			recalculateStorage();

			renderUnused();
			switchMainTab('unused');
			showToast(mcsData.i18n.scanComplete + ' ' + mcsData.i18n.unusedItemsFound.replace('%s', state.unusedItems.length), 'success');
		}

		scanBatch(0);
	}

	function runUnregisteredScan() {
		if (state.scanning) return;
		state.scanning = true;

		var $btn = $('#mcs-btn-scan-unregistered');
		if (!setButtonLoading($btn, true)) return;

		ajax('mcs_scan_unregistered').done(function (response) {
			state.scanning = false;
			setButtonLoading($btn, false, '<span class="dashicons dashicons-warning"></span> ' + escHtml(mcsData.i18n.scanUnregisteredFiles));

			if (!response.success) {
				showToast(mcsData.i18n.error, 'error');
				return;
			}

			state.unregisteredItems = response.data.items;
			animateBadge('#mcs-badge-unregistered', state.unregisteredItems.length);

			renderUnregisteredList();
			switchMainTab('unregistered');
			showToast(mcsData.i18n.scanComplete + ' ' + mcsData.i18n.unregFilesFound.replace('%s', state.unregisteredItems.length), 'success');
		}).fail(function () {
			state.scanning = false;
			setButtonLoading($btn, false, '<span class="dashicons dashicons-warning"></span> ' + escHtml(mcsData.i18n.scanUnregisteredFiles));
			showToast(mcsData.i18n.error, 'error');
		});
	}

	/**
	 * Animate badge appearance with count.
	 */
	function animateBadge(selector, count) {
		var $badge = $(selector);
		$badge.text(count);
		if (count > 0) {
			$badge.removeClass('mcs-hidden mcs-badge-animate');
			// Force reflow for re-animation
			void $badge[0].offsetWidth;
			$badge.addClass('mcs-badge-animate');
		} else {
			$badge.addClass('mcs-hidden');
		}
	}

	// ==================================================================
	// Duplicates
	// ==================================================================

	function runDuplicatesScan() {
		if (state.scanning) return;
		state.scanning = true;

		var method = $('#mcs-dup-method').val() || 'all';

		var $btn1 = $('#mcs-btn-scan-duplicates');
		var $btn2 = $('#mcs-btn-scan-duplicates-dash');
		setButtonLoading($btn1, true);
		setButtonLoading($btn2, true);

		ajax('mcs_scan_duplicates', { method: method }).done(function (response) {
			state.scanning = false;
			setButtonLoading($btn1, false, escHtml(mcsData.i18n.scanForDuplicates));
			setButtonLoading($btn2, false, '<span class="dashicons dashicons-admin-page"></span> ' + escHtml(mcsData.i18n.findDuplicates));

			if (!response.success) {
				showToast(mcsData.i18n.error, 'error');
				return;
			}

			state.duplicateGroups = response.data.groups;
			$('#mcs-stat-duplicates').text(state.duplicateGroups.length);
			animateBadge('#mcs-badge-duplicates', state.duplicateGroups.length);
			recalculateStorage();

			renderDuplicates();
			switchMainTab('duplicates');
			showToast(mcsData.i18n.dupGroupsFound.replace('%s', state.duplicateGroups.length), 'success');
		}).fail(function () {
			state.scanning = false;
			setButtonLoading($btn1, false, escHtml(mcsData.i18n.scanForDuplicates));
			setButtonLoading($btn2, false, '<span class="dashicons dashicons-admin-page"></span> ' + escHtml(mcsData.i18n.findDuplicates));
			showToast(mcsData.i18n.error, 'error');
		});
	}

	function renderDuplicates() {
		var $container = $('#mcs-dup-groups');
		$container.empty();

		if (state.duplicateGroups.length === 0) {
			$container.html('<div class="mcs-empty-state"><span class="dashicons dashicons-yes-alt"></span>' + escHtml(mcsData.i18n.noDuplicatesFound) + '</div>');
			return;
		}

		$.each(state.duplicateGroups, function (i, group) {
			var html = '<div class="mcs-dup-group" data-group="' + group.group_id + '">';
			html += '<div class="mcs-dup-group-header">';
			html += '<span class="mcs-dup-group-title">' + escHtml(mcsData.i18n.groupTitle.replace('%1$s', group.group_id).replace('%2$s', 1 + group.duplicates.length)) + '</span>';
			html += '<span class="mcs-dup-match-type ' + escAttr(group.match_type) + '">' + escHtml(group.match_type.replace('_', ' ')) + '</span>';
			html += '</div>';

			html += '<div class="mcs-dup-items">';

			// Original.
			html += renderDupItem(group.original, true);

			// Duplicates.
			$.each(group.duplicates, function (j, dup) {
				html += renderDupItem(dup, false);
			});

			html += '</div>';

			// Actions.
			var dupIds = group.duplicates.map(function (d) { return d.id; }).join(',');
			html += '<div class="mcs-dup-group-actions">';
			html += '<button type="button" class="button button-primary mcs-btn-merge-group" data-original="' + group.original.id + '" data-duplicates="' + dupIds + '">' + escHtml(mcsData.i18n.mergeKeepOriginal) + '</button>';
			html += '<button type="button" class="button mcs-btn-compare-group" data-group="' + i + '">' + escHtml(mcsData.i18n.compareSideBySide) + '</button>';
			html += '</div>';

			html += '</div>';
			$container.append(html);
		});
	}

	function renderDupItem(item, isOriginal) {
		var thumbHtml;
		if (item.thumbnail && item.mime && item.mime.indexOf('image') === 0) {
			thumbHtml = '<img src="' + escAttr(item.thumbnail) + '" alt="" loading="lazy" />';
		} else {
			thumbHtml = '<span class="dashicons dashicons-media-default" style="font-size:48px;color:#94a3b8;"></span>';
		}

		var cls = isOriginal ? 'mcs-dup-item mcs-dup-original' : 'mcs-dup-item';
		var label = isOriginal ? mcsData.i18n.original : mcsData.i18n.duplicate;

		return '<div class="' + cls + '" data-id="' + item.id + '">' +
			'<span class="mcs-dup-item-label">' + label + '</span>' +
			'<div class="mcs-dup-thumb">' + thumbHtml + '</div>' +
			'<div class="mcs-dup-info">' +
			'<span class="mcs-dup-name">' + escHtml(item.filename) + '</span>' +
			'<span class="mcs-dup-meta">' + escHtml(mcsData.i18n.idLabel.replace('%s', item.id)) + ' &middot; ' + formatBytes(item.filesize) + '</span>' +
			'</div></div>';
	}

	// ==================================================================
	// Optimizer
	// ==================================================================

	function runBulkOptimize() {
		if (state.optimizing) return;
		state.optimizing = true;
		state.optimizationResults = [];
		state.totalOptSaved = 0;
		state.scanStartTime = Date.now();

		var $btn = $('#mcs-btn-bulk-optimize');
		if (!setButtonLoading($btn, true)) return;
		$('#mcs-opt-progress').removeClass('mcs-hidden');
		$('#mcs-opt-results').removeClass('mcs-hidden');
		$('#mcs-opt-table-body').empty();

		function optimizeBatch(offset) {
			ajax('mcs_optimize_bulk', {
				offset: offset,
				limit: 5,
				quality: $('#mcs-opt-quality').val(),
				max_width: $('#mcs-opt-max-width').val(),
				max_height: $('#mcs-opt-max-height').val(),
				webp: $('#mcs-opt-webp').prop('checked') ? 1 : 0,
				strip_exif: $('#mcs-opt-strip-exif').prop('checked') ? 1 : 0,
			}).done(function (response) {
				if (!response.success) {
					showToast(mcsData.i18n.error, 'error');
					finishOptimize();
					return;
				}

				var d = response.data;
				state.optimizationResults = state.optimizationResults.concat(d.results);
				state.totalOptSaved += d.batch_saved;

				updateProgress('#mcs-opt-progress', d.processed, d.total);
				renderOptimizationBatch(d.results, d.total);

				$('#mcs-opt-summary').html(
					'<span><strong>' + escHtml(mcsData.i18n.processed.replace('%1$s', d.processed).replace('%2$s', d.total)) + '</strong></span>' +
					'<span><strong>' + escHtml(mcsData.i18n.totalSaved.replace('%s', formatBytes(state.totalOptSaved))) + '</strong></span>'
				);

				if (!d.done) {
					optimizeBatch(d.processed);
				} else {
					finishOptimize();
				}
			}).fail(function () {
				showToast(mcsData.i18n.error, 'error');
				finishOptimize();
			});
		}

		function finishOptimize() {
			state.optimizing = false;
			state.scanStartTime = null;
			setButtonLoading($btn, false, '<span class="dashicons dashicons-performance"></span> ' + escHtml(mcsData.i18n.bulkOptimizeAllImages));
			showToast(mcsData.i18n.optimizeComplete + ' ' + mcsData.i18n.saved.replace('%s', formatBytes(state.totalOptSaved)), 'success');
			loadStats();
		}

		optimizeBatch(0);
	}

	function renderOptimizationBatch(results, totalImages) {
		var $tbody = $('#mcs-opt-table-body');

		// Find max original_size from all results for bar scaling
		var maxSize = 0;
		state.optimizationResults.forEach(function (r) {
			if (r.original_size > maxSize) maxSize = r.original_size;
		});

		$.each(results, function (i, r) {
			var savedClass = r.saved > 0 ? 'mcs-opt-saved-positive' : 'mcs-opt-saved-zero';
			var savedText = r.saved > 0 ? '-' + formatBytes(r.saved) + ' (' + r.saved_percent + '%)' : mcsData.i18n.noChange;
			var actions = r.actions ? r.actions.join(', ') : '';

			// Calculate bar widths (max 120px)
			var maxBarWidth = 120;
			var beforeBarWidth = maxSize > 0 ? Math.max(4, (r.original_size / maxSize) * maxBarWidth) : maxBarWidth;
			var afterBarWidth = maxSize > 0 ? Math.max(4, (r.optimized_size / maxSize) * maxBarWidth) : maxBarWidth;

			$tbody.append(
				'<tr>' +
				'<td>' + escHtml(mcsData.i18n.idLabel.replace('%s', r.attachment_id)) + '</td>' +
				'<td><div class="mcs-size-bar-wrap"><div class="mcs-size-bar mcs-bar-before" style="width:' + beforeBarWidth + 'px;"></div> ' + formatBytes(r.original_size) + '</div></td>' +
				'<td><div class="mcs-size-bar-wrap"><div class="mcs-size-bar mcs-bar-after" style="width:' + afterBarWidth + 'px;"></div> ' + formatBytes(r.optimized_size) + '</div></td>' +
				'<td class="' + savedClass + '">' + savedText + '</td>' +
				'<td>' + escHtml(actions) + '</td>' +
				'</tr>'
			);
		});
	}

	// ==================================================================
	// Deletion / Trash / Undo
	// ==================================================================

	function trashAttachments(ids) {
		var dryRun = $('#mcs-dry-run').prop('checked') ? 1 : 0;

		// Store items for potential undo
		state.undoDeletedItems = state.unusedItems.filter(function (item) {
			return ids.indexOf(String(item.id)) !== -1 || ids.indexOf(item.id) !== -1;
		});
		state.undoDeletedIds = ids;

		// Animate items being removed
		ids.forEach(function (id) {
			$('.mcs-media-item[data-id="' + id + '"], .mcs-list-item[data-id="' + id + '"]').addClass('mcs-removing');
		});

		// Delay the actual removal for animation
		setTimeout(function () {
			ajax('mcs_trash_attachments', { ids: ids, dry_run: dryRun }).done(function (response) {
				if (!response.success) {
					showToast(mcsData.i18n.error, 'error');
					// Remove animation class on failure
					$('.mcs-removing').removeClass('mcs-removing');
					return;
				}

				var d = response.data;
				var prefix = d.dry_run ? mcsData.i18n.dryRunPrefix + ' ' : '';
				showToast(
					prefix + d.trashed + ' ' + mcsData.i18n.trashed + ' ' +
					mcsData.i18n.spaceRecovered + ' ' + formatBytes(d.space),
					'success'
				);

				if (d.errors && d.errors.length > 0) {
					showToast(d.errors.join('<br>'), 'error');
				}

				if (!d.dry_run) {
					removeFromUnusedList(ids);
					recalculateStorage();
					loadStats();
					showUndoToast(mcsData.i18n.itemsTrashed.replace('%s', d.trashed), ids);
				}
			}).fail(function () {
				showToast(mcsData.i18n.error, 'error');
				$('.mcs-removing').removeClass('mcs-removing');
			});
		}, 300);
	}

	function deleteAttachments(ids) {
		var dryRun = $('#mcs-dry-run').prop('checked') ? 1 : 0;

		// Animate items being removed
		ids.forEach(function (id) {
			$('.mcs-media-item[data-id="' + id + '"], .mcs-list-item[data-id="' + id + '"]').addClass('mcs-removing');
		});

		setTimeout(function () {
			ajax('mcs_delete_attachments', { ids: ids, dry_run: dryRun }).done(function (response) {
				if (!response.success) {
					showToast(mcsData.i18n.error, 'error');
					$('.mcs-removing').removeClass('mcs-removing');
					return;
				}

				var d = response.data;
				var prefix = d.dry_run ? mcsData.i18n.dryRunPrefix + ' ' : '';
				showToast(
					prefix + d.deleted + ' ' + mcsData.i18n.deleted + ' ' +
					mcsData.i18n.spaceRecovered + ' ' + formatBytes(d.space),
					'success'
				);

				if (d.errors && d.errors.length > 0) {
					showToast(d.errors.join('<br>'), 'error');
				}

				if (!d.dry_run) {
					removeFromUnusedList(ids);
					recalculateStorage();
					loadStats();
				}
			}).fail(function () {
				showToast(mcsData.i18n.error, 'error');
				$('.mcs-removing').removeClass('mcs-removing');
			});
		}, 300);
	}

	function deleteUnregisteredFiles(paths) {
		var dryRun = $('#mcs-dry-run').prop('checked') ? 1 : 0;

		ajax('mcs_delete_unregistered', { paths: paths, dry_run: dryRun }).done(function (response) {
			if (!response.success) {
				showToast(mcsData.i18n.error, 'error');
				return;
			}

			var d = response.data;
			var prefix = d.dry_run ? mcsData.i18n.dryRunPrefix + ' ' : '';
			showToast(
				prefix + d.deleted + ' ' + mcsData.i18n.deleted + ' ' +
				mcsData.i18n.spaceRecovered + ' ' + formatBytes(d.space),
				'success'
			);

			if (!d.dry_run) {
				state.unregisteredItems = state.unregisteredItems.filter(function (item) {
					return paths.indexOf(item.path) === -1;
				});
				animateBadge('#mcs-badge-unregistered', state.unregisteredItems.length);
				renderUnregisteredList();
			}
		}).fail(function () {
			showToast(mcsData.i18n.error, 'error');
		});
	}

	function removeFromUnusedList(ids) {
		var idSet = {};
		$.each(ids, function (i, id) { idSet[id] = true; });

		state.unusedItems = state.unusedItems.filter(function (item) {
			return !idSet[item.id];
		});

		animateBadge('#mcs-badge-unused', state.unusedItems.length);
		recalculateStorage();
		renderUnused();
	}

	/**
	 * Show undo toast (5 second window) after delete/trash operations.
	 */
	function showUndoToast(message, ids) {
		// Also show the undo bar for backward compat
		showUndoBar(message);

		// Show a special undo toast with 5 second window
		var $container = $('#mcs-notices');
		var toastId = 'mcs-undo-toast-' + Date.now();
		var html = '<div class="mcs-toast mcs-toast-warning" id="' + toastId + '">' +
			'<div class="mcs-toast-icon"><span class="dashicons dashicons-undo"></span></div>' +
			'<div class="mcs-toast-body">' + escHtml(message) + ' <a href="#" class="mcs-undo-toast-btn" style="font-weight:700;color:#4f46e5;text-decoration:underline;">' + escHtml(mcsData.i18n.undo) + '</a></div>' +
			'<div class="mcs-toast-progress" style="width:100%;"></div>' +
			'</div>';
		$container.prepend(html);

		var $toast = $('#' + toastId);
		var $progress = $toast.find('.mcs-toast-progress');
		var undoDuration = 5000;
		var startTime = Date.now();

		var progressInterval = setInterval(function () {
			var elapsed = Date.now() - startTime;
			var remaining = Math.max(0, 1 - elapsed / undoDuration);
			$progress.css('width', (remaining * 100) + '%');
			if (remaining <= 0) clearInterval(progressInterval);
		}, 50);

		// Undo handler
		$toast.find('.mcs-undo-toast-btn').on('click', function (e) {
			e.preventDefault();
			clearInterval(progressInterval);
			performUndo();
			$toast.addClass('mcs-toast-out');
			setTimeout(function () { $toast.remove(); }, 300);
		});

		setTimeout(function () {
			clearInterval(progressInterval);
			$toast.addClass('mcs-toast-out');
			setTimeout(function () { $toast.remove(); }, 300);
		}, undoDuration);
	}

	function performUndo() {
		ajax('mcs_undo_last_action').done(function (response) {
			if (response.success) {
				showToast(mcsData.i18n.undoSuccess + ' ' + mcsData.i18n.restored.replace('%s', response.data.restored), 'success');
				// Re-add items to the unused list if we stored them
				if (state.undoDeletedItems.length > 0) {
					state.unusedItems = state.unusedItems.concat(state.undoDeletedItems);
					state.undoDeletedItems = [];
					state.undoDeletedIds = [];
					recalculateStorage();
					renderUnused();
				}
				loadStats();
			} else {
				showToast(response.data && response.data.errors ? response.data.errors.join(', ') : mcsData.i18n.error, 'error');
			}
		});
	}

	function showUndoBar(message) {
		// Clear any existing timer
		if (state.undoTimer) {
			clearInterval(state.undoTimer);
			state.undoTimer = null;
		}

		$('#mcs-undo-message').text(message);
		var $bar = $('#mcs-undo-bar');
		$bar.removeClass('mcs-hidden');

		// Add countdown visual
		var $countdown = $bar.find('.mcs-undo-countdown');
		if (!$countdown.length) {
			$bar.append('<div class="mcs-undo-countdown" style="width:100%;"></div>');
			$countdown = $bar.find('.mcs-undo-countdown');
		}

		var duration = 30000; // 30 seconds
		var startTime = Date.now();
		$countdown.css('width', '100%');

		state.undoTimer = setInterval(function () {
			var elapsed = Date.now() - startTime;
			var remaining = Math.max(0, 1 - elapsed / duration);
			$countdown.css('width', (remaining * 100) + '%');
			if (remaining <= 0) {
				clearInterval(state.undoTimer);
				state.undoTimer = null;
				$bar.slideUp(200);
			}
		}, 50);
	}

	// ==================================================================
	// Settings
	// ==================================================================

	function loadSettings() {
		ajax('mcs_get_settings').done(function (response) {
			if (!response.success) return;

			var s = response.data.settings;
			if (s) {
				$('#mcs-sched-enabled').prop('checked', s.enabled);
				$('#mcs-sched-frequency').val(s.frequency);
				$('#mcs-sched-email').prop('checked', s.email_report);
				$('#mcs-sched-email-addr').val(s.email_address);
				$('#mcs-sched-auto-trash').prop('checked', s.auto_trash);
				$('#mcs-sched-auto-trash-days').val(s.auto_trash_days);
				$('#mcs-safe-mode').prop('checked', s.safe_mode);
			}

			$('#mcs-dup-threshold').val(response.data.threshold);
			$('#mcs-dup-threshold-val').text(response.data.threshold);

			renderScanHistory(response.data.history || []);
		});
	}

	function renderScanHistory(history) {
		var $container = $('#mcs-scan-history-table');
		$container.empty();

		if (history.length === 0) {
			$container.html('<p style="color:#94a3b8;">' + escHtml(mcsData.i18n.noScanHistory) + '</p>');
			return;
		}

		var html = '<table class="mcs-history-table">';
		html += '<thead><tr><th>' + escHtml(mcsData.i18n.historyDate) + '</th><th>' + escHtml(mcsData.i18n.historyUnused) + '</th><th>' + escHtml(mcsData.i18n.historyDuplicates) + '</th><th>' + escHtml(mcsData.i18n.historyUnregistered) + '</th><th>' + escHtml(mcsData.i18n.historyAutoTrashed) + '</th></tr></thead><tbody>';

		$.each(history, function (i, entry) {
			html += '<tr>';
			html += '<td>' + escHtml(entry.date) + '</td>';
			html += '<td>' + (entry.unused_count || 0) + ' (' + formatBytes(entry.unused_size || 0) + ')</td>';
			html += '<td>' + (entry.duplicate_groups || 0) + '</td>';
			html += '<td>' + (entry.unregistered || 0) + '</td>';
			html += '<td>' + (entry.auto_trashed || 0) + '</td>';
			html += '</tr>';
		});

		html += '</tbody></table>';
		$container.html(html);
	}

	// ==================================================================
	// Lightbox with Zoom
	// ==================================================================

	function openLightbox(url, name) {
		$('#mcs-lightbox-img').attr('src', url).removeClass('mcs-zoomed');
		$('#mcs-lightbox-info').text(name || '');
		$('#mcs-lightbox').removeClass('mcs-hidden');
	}

	function closeLightbox() {
		$('#mcs-lightbox').addClass('mcs-hidden');
		$('#mcs-lightbox-img').attr('src', '').removeClass('mcs-zoomed');
	}

	function toggleLightboxZoom() {
		var $img = $('#mcs-lightbox-img');
		$img.toggleClass('mcs-zoomed');
	}

	// ==================================================================
	// View Usage
	// ==================================================================

	function viewUsage(id) {
		ajax('mcs_get_usage', { attachment_id: id }).done(function (response) {
			if (!response.success) {
				showToast(mcsData.i18n.error, 'error');
				return;
			}

			var d = response.data;
			var message;

			if (d.count === 0) {
				message = mcsData.i18n.noDetectedUsage.replace('%s', d.attachment_id);
			} else {
				message = mcsData.i18n.usedInLocations.replace('%1$s', d.attachment_id).replace('%2$s', d.count) + '\n\n';
				$.each(d.usages, function (i, u) {
					message += '- [' + u.source + '] ' + u.context + '\n';
				});
			}

			showModal(message, function () { /* just close */ }, { title: mcsData.i18n.usageDetails });
		}).fail(function () {
			showToast(mcsData.i18n.error, 'error');
		});
	}

	// ==================================================================
	// Keyboard Shortcuts
	// ==================================================================

	function initKeyboardShortcuts() {
		$(document).on('keydown', function (e) {
			// Only handle shortcuts when not typing in an input
			if ($(e.target).is('input, textarea, select')) return;

			// Ctrl/Cmd + A: Select all visible checkboxes
			if ((e.ctrlKey || e.metaKey) && e.key === 'a') {
				var $panel = $('.mcs-main-panel.active');
				if ($panel.attr('id') === 'mcs-panel-unused') {
					e.preventDefault();
					var allChecked = $('.mcs-unused-cb:not(:checked)').length === 0;
					$('.mcs-unused-cb').prop('checked', !allChecked);
					$('#mcs-select-all-unused').prop('checked', !allChecked);
					$('.mcs-media-item').toggleClass('selected', !allChecked);
					updateSelectedCount();
				}
			}

			// Delete/Backspace: Trash selected (with confirmation)
			if (e.key === 'Delete' || e.key === 'Backspace') {
				var $activePanel = $('.mcs-main-panel.active');
				if ($activePanel.attr('id') === 'mcs-panel-unused') {
					var ids = getSelected('.mcs-unused-cb');
					if (ids.length > 0) {
						e.preventDefault();
						showModal(mcsData.i18n.deleteConfirm, function () {
							trashAttachments(ids);
						}, { title: mcsData.i18n.trashItems, danger: true, confirmText: mcsData.i18n.moveToTrash });
					}
				}
			}

			// Escape: Close any open modal/lightbox
			if (e.key === 'Escape') {
				if ($('#mcs-lightbox').is(':visible')) {
					closeLightbox();
				} else if (!$('#mcs-modal').hasClass('mcs-hidden')) {
					hideModal();
				} else if ($('#mcs-compare-modal').is(':visible')) {
					$('#mcs-compare-modal').addClass('mcs-hidden');
				}
			}
		});
	}

	/**
	 * Shift+Click range selection for checkboxes.
	 */
	function initRangeSelect() {
		$(document).on('click', '.mcs-unused-cb', function (e) {
			var $checkboxes = $('.mcs-unused-cb');
			var currentIndex = $checkboxes.index(this);

			if (e.shiftKey && state.lastShiftIndex >= 0 && state.lastShiftIndex !== currentIndex) {
				var start = Math.min(state.lastShiftIndex, currentIndex);
				var end = Math.max(state.lastShiftIndex, currentIndex);
				var isChecked = $(this).prop('checked');

				$checkboxes.slice(start, end + 1).each(function () {
					$(this).prop('checked', isChecked);
					$(this).closest('.mcs-media-item, .mcs-list-item').toggleClass('selected', isChecked);
				});
			}

			state.lastShiftIndex = currentIndex;
			updateSelectedCount();
		});
	}

	// ==================================================================
	// Export Report
	// ==================================================================

	function exportReport() {
		var report = mcsData.i18n.reportTitle + '\n';
		report += '============================\n\n';
		report += mcsData.i18n.reportGenerated + ' ' + new Date().toISOString() + '\n\n';

		if (state.statsData) {
			report += mcsData.i18n.reportTotalMedia + ' ' + (state.statsData.total_attachments || 0) + '\n';
			report += mcsData.i18n.reportTotalDisk + ' ' + formatBytes(state.statsData.total_disk_usage || 0) + '\n';
		}

		report += mcsData.i18n.reportUnusedItems + ' ' + state.unusedItems.length + '\n';
		report += mcsData.i18n.reportDupGroups + ' ' + state.duplicateGroups.length + '\n';
		report += mcsData.i18n.reportUnregFiles + ' ' + state.unregisteredItems.length + '\n\n';

		if (state.unusedItems.length > 0) {
			report += mcsData.i18n.reportUnusedDetails + '\n';
			report += '---------------------\n';
			$.each(state.unusedItems, function (i, item) {
				report += item.id + ', ' + item.filename + ', ' + formatBytes(item.filesize) + ', ' + item.mime + '\n';
			});
		}

		var blob = new Blob([report], { type: 'text/plain' });
		var url = URL.createObjectURL(blob);
		var a = document.createElement('a');
		a.href = url;
		a.download = 'media-cleanup-report.txt';
		a.click();
		URL.revokeObjectURL(url);

		showToast(mcsData.i18n.reportExported, 'success');
	}

	// ==================================================================
	// Initialization
	// ==================================================================

	function init() {
		loadStats();

		// Show undo bar if there's a last action.
		if (mcsData.lastAction && mcsData.lastAction.type === 'trash') {
			showUndoBar(mcsData.i18n.itemsTrashedRecently.replace('%s', mcsData.lastAction.ids.length));
		}

		// Main tab switching.
		$(document).on('click', '.mcs-main-tab', function () {
			switchMainTab($(this).data('main-tab'));
		});

		// Scan buttons.
		$('#mcs-btn-scan').on('click', runUnusedScan);
		$('#mcs-btn-scan-unregistered').on('click', runUnregisteredScan);
		$('#mcs-btn-scan-duplicates, #mcs-btn-scan-duplicates-dash').on('click', runDuplicatesScan);
		$('#mcs-btn-bulk-optimize').on('click', runBulkOptimize);

		// Quick action buttons
		$('#mcs-btn-full-scan').on('click', function () {
			runUnusedScan();
		});
		$('#mcs-btn-quick-cleanup').on('click', function () {
			if (state.unusedItems.length === 0) {
				showToast(mcsData.i18n.runScanFirst, 'warning');
				return;
			}
			switchMainTab('unused');
		});
		$('#mcs-btn-export-report').on('click', exportReport);

		// View toggle with smooth transition.
		$(document).on('click', '.mcs-view-btn', function () {
			var newView = $(this).data('view');
			if (newView === state.currentView) return;

			$('.mcs-view-btn').removeClass('active');
			$(this).addClass('active');

			// Fade out current view
			var $currentContainer = state.currentView === 'grid' ? $('#mcs-unused-grid') : $('#mcs-unused-list-view');
			$currentContainer.addClass('mcs-view-transitioning');

			setTimeout(function () {
				state.currentView = newView;
				renderUnused();

				var $newContainer = newView === 'grid' ? $('#mcs-unused-grid') : $('#mcs-unused-list-view');
				$newContainer.addClass('mcs-view-transitioning');

				// Force reflow
				void $newContainer[0].offsetWidth;
				$newContainer.removeClass('mcs-view-transitioning');
				$currentContainer.removeClass('mcs-view-transitioning');
			}, 150);
		});

		// Select all -- unused.
		$('#mcs-select-all-unused').on('change', function () {
			var checked = $(this).prop('checked');
			$('.mcs-unused-cb').prop('checked', checked);
			$('.mcs-media-item').toggleClass('selected', checked);
			updateSelectedCount();
		});

		// Select all -- unregistered.
		$('#mcs-select-all-unregistered').on('change', function () {
			$('.mcs-unregistered-cb').prop('checked', $(this).prop('checked'));
		});

		// Individual checkbox toggle.
		$(document).on('change', '.mcs-unused-cb', function () {
			$(this).closest('.mcs-media-item, .mcs-list-item').toggleClass('selected', $(this).prop('checked'));
			updateSelectedCount();
		});

		// Trash selected.
		$('#mcs-btn-trash-selected').on('click', function () {
			var ids = getSelected('.mcs-unused-cb');
			if (ids.length === 0) {
				showToast(mcsData.i18n.noSelection, 'warning');
				return;
			}
			showModal(mcsData.i18n.deleteConfirm, function () {
				trashAttachments(ids);
			}, { title: mcsData.i18n.trashItems, confirmText: mcsData.i18n.moveToTrash });
		});

		// Delete selected permanently.
		$('#mcs-btn-delete-selected').on('click', function () {
			var ids = getSelected('.mcs-unused-cb');
			if (ids.length === 0) {
				showToast(mcsData.i18n.noSelection, 'warning');
				return;
			}
			showModal(mcsData.i18n.permDelete, function () {
				deleteAttachments(ids);
			}, { title: mcsData.i18n.deletePermanently, danger: true, confirmText: mcsData.i18n.deletePermanently });
		});

		// Trash all unused.
		$('#mcs-btn-trash-all').on('click', function () {
			if (state.unusedItems.length === 0) {
				showToast(mcsData.i18n.noSelection, 'warning');
				return;
			}
			showModal(mcsData.i18n.deleteAll, function () {
				var allIds = state.unusedItems.map(function (item) { return item.id; });
				trashAttachments(allIds);
			}, { title: mcsData.i18n.trashAllUnused, danger: true, confirmText: mcsData.i18n.trashAll });
		});

		// Delete unregistered files.
		$('#mcs-btn-delete-unregistered').on('click', function () {
			var paths = getSelected('.mcs-unregistered-cb');
			if (paths.length === 0) {
				showToast(mcsData.i18n.noSelection, 'warning');
				return;
			}
			showModal(mcsData.i18n.permDelete, function () {
				deleteUnregisteredFiles(paths);
			}, { title: mcsData.i18n.deleteFiles, danger: true, confirmText: mcsData.i18n.deleteFiles });
		});

		// Whitelist (ignore) selected.
		$('#mcs-btn-whitelist-selected').on('click', function () {
			var ids = getSelected('.mcs-unused-cb');
			if (ids.length === 0) {
				showToast(mcsData.i18n.noSelection, 'warning');
				return;
			}
			var $btn = $(this);
			setButtonLoading($btn, true);
			ajax('mcs_add_to_whitelist', { ids: ids }).done(function (response) {
				setButtonLoading($btn, false);
				if (response.success) {
					showToast(ids.length + ' ' + mcsData.i18n.whitelisted, 'success');
					removeFromUnusedList(ids);
				}
			}).fail(function () {
				setButtonLoading($btn, false);
			});
		});

		// Ignore single item.
		$(document).on('click', '.mcs-action-ignore', function (e) {
			e.preventDefault();
			var id = $(this).data('id');
			ajax('mcs_add_to_whitelist', { ids: [id] }).done(function (response) {
				if (response.success) {
					showToast(mcsData.i18n.whitelisted, 'success');
					removeFromUnusedList([id]);
				}
			});
		});

		// Export CSV.
		$('#mcs-btn-export-unused').on('click', function () {
			if (state.unusedItems.length === 0) {
				showToast(mcsData.i18n.noItemsToExport, 'warning');
				return;
			}

			var $btn = $(this);
			setButtonLoading($btn, true);

			ajax('mcs_export_unused', {
				items: JSON.stringify(state.unusedItems),
			}).done(function (response) {
				setButtonLoading($btn, false);
				if (!response.success) {
					showToast(mcsData.i18n.error, 'error');
					return;
				}

				// Download CSV.
				var blob = new Blob([response.data.csv], { type: 'text/csv' });
				var url = URL.createObjectURL(blob);
				var a = document.createElement('a');
				a.href = url;
				a.download = 'unused-media-export.csv';
				a.click();
				URL.revokeObjectURL(url);

				showToast(mcsData.i18n.exported, 'success');
			}).fail(function () {
				setButtonLoading($btn, false);
			});
		});

		// Undo.
		$('#mcs-btn-undo').on('click', function () {
			var $btn = $(this);
			setButtonLoading($btn, true);
			ajax('mcs_undo_last_action').done(function (response) {
				setButtonLoading($btn, false);
				if (response.success) {
					showToast(mcsData.i18n.undoSuccess + ' ' + mcsData.i18n.restored.replace('%s', response.data.restored), 'success');
					if (state.undoTimer) {
						clearInterval(state.undoTimer);
						state.undoTimer = null;
					}
					$('#mcs-undo-bar').slideUp(200);
					loadStats();
				} else {
					showToast(response.data.errors ? response.data.errors.join(', ') : mcsData.i18n.error, 'error');
				}
			}).fail(function () {
				setButtonLoading($btn, false);
			});
		});

		// View usage link.
		$(document).on('click', '.mcs-view-usage', function (e) {
			e.preventDefault();
			viewUsage($(this).data('id'));
		});

		// Modal confirm/cancel.
		$('#mcs-modal-confirm').on('click', function () {
			if (state.modalCallback) state.modalCallback();
			hideModal();
		});
		$('#mcs-modal-cancel').on('click', hideModal);
		$('#mcs-modal').on('click', function (e) {
			if (e.target === this) hideModal();
		});

		// Lightbox with zoom.
		$(document).on('click', '.mcs-media-thumb[data-lightbox-url], .mcs-list-thumb[data-lightbox-url]', function () {
			var url = $(this).data('lightbox-url');
			var name = $(this).data('lightbox-name');
			if (url) openLightbox(url, name);
		});
		$('#mcs-lightbox-close').on('click', closeLightbox);
		$('#mcs-lightbox').on('click', function (e) {
			if (e.target === this) closeLightbox();
		});

		// Lightbox zoom on image click
		$(document).on('click', '#mcs-lightbox-img', function (e) {
			e.stopPropagation();
			toggleLightboxZoom();
		});

		// Merge duplicates.
		$(document).on('click', '.mcs-btn-merge-group', function () {
			var $btn = $(this);
			var originalId = $btn.data('original');
			var dupIds = String($btn.data('duplicates')).split(',').map(Number);

			showModal(mcsData.i18n.mergeConfirm, function () {
				setButtonLoading($btn, true);
				ajax('mcs_merge_duplicates', {
					original_id: originalId,
					duplicate_ids: dupIds,
					delete_dupes: 1,
				}).done(function (response) {
					setButtonLoading($btn, false);
					if (response.success) {
						showToast(mcsData.i18n.mergedDuplicates.replace('%1$s', response.data.merged).replace('%2$s', response.data.references_updated), 'success');
						$btn.closest('.mcs-dup-group').fadeOut(400, function () {
							$(this).remove();
						});
						recalculateStorage();
						loadStats();
					} else {
						showToast(mcsData.i18n.error, 'error');
					}
				}).fail(function () {
					setButtonLoading($btn, false);
				});
			}, { title: mcsData.i18n.mergeDuplicates, confirmText: mcsData.i18n.mergeKeepOriginal });
		});

		// Compare duplicates side by side.
		$(document).on('click', '.mcs-btn-compare-group', function () {
			var groupIdx = $(this).data('group');
			var group = state.duplicateGroups[groupIdx];
			if (!group) return;

			var $view = $('#mcs-compare-view');
			$view.empty();

			// Original.
			var origThumb = group.original.thumbnail || group.original.url || '';
			$view.append(
				'<div class="mcs-compare-item">' +
				'<span class="mcs-compare-label">' + escHtml(mcsData.i18n.original) + '</span>' +
				(origThumb ? '<img src="' + escAttr(origThumb) + '" alt="" />' : '<span class="dashicons dashicons-media-default" style="font-size:64px;color:#94a3b8;display:block;margin:20px auto;"></span>') +
				'<div class="mcs-compare-meta">' + escHtml(group.original.filename) + '<br>' + formatBytes(group.original.filesize) +
				(group.original.width ? '<br>' + group.original.width + ' x ' + group.original.height + 'px' : '') +
				'</div>' +
				'</div>'
			);

			// Duplicates with diff highlights.
			$.each(group.duplicates, function (i, dup) {
				var dupThumb = dup.thumbnail || dup.url || '';
				var sizeDiff = dup.filesize - group.original.filesize;
				var sizeMatch = sizeDiff === 0;
				var diffHtml = '';

				if (sizeMatch) {
					diffHtml = '<div class="mcs-compare-diff mcs-diff-same">' + escHtml(mcsData.i18n.identicalSize) + '</div>';
				} else {
					var diffLabel = sizeDiff > 0 ? '+' + mcsData.i18n.larger.replace('%s', formatBytes(sizeDiff)) : mcsData.i18n.smaller.replace('%s', formatBytes(Math.abs(sizeDiff)));
					diffHtml = '<div class="mcs-compare-diff mcs-diff-different">' + diffLabel + '</div>';
				}

				$view.append(
					'<div class="mcs-compare-item">' +
					'<span class="mcs-compare-label">' + escHtml(mcsData.i18n.duplicate) + '</span>' +
					(dupThumb ? '<img src="' + escAttr(dupThumb) + '" alt="" />' : '<span class="dashicons dashicons-media-default" style="font-size:64px;color:#94a3b8;display:block;margin:20px auto;"></span>') +
					'<div class="mcs-compare-meta">' + escHtml(dup.filename) + '<br>' + formatBytes(dup.filesize) +
					(dup.width ? '<br>' + dup.width + ' x ' + dup.height + 'px' : '') +
					'</div>' +
					diffHtml +
					'</div>'
				);
			});

			$('#mcs-compare-modal').removeClass('mcs-hidden');
		});

		$('#mcs-compare-close').on('click', function () {
			$('#mcs-compare-modal').addClass('mcs-hidden');
		});
		$('#mcs-compare-modal').on('click', function (e) {
			if (e.target === this) $(this).addClass('mcs-hidden');
		});

		// Settings form.
		$('#mcs-settings-form').on('submit', function (e) {
			e.preventDefault();

			var $btn = $('#mcs-btn-save-settings');
			setButtonLoading($btn, true);

			ajax('mcs_save_settings', {
				scheduled_enabled: $('#mcs-sched-enabled').prop('checked') ? 1 : 0,
				scheduled_frequency: $('#mcs-sched-frequency').val(),
				email_report: $('#mcs-sched-email').prop('checked') ? 1 : 0,
				email_address: $('#mcs-sched-email-addr').val(),
				auto_trash: $('#mcs-sched-auto-trash').prop('checked') ? 1 : 0,
				auto_trash_days: $('#mcs-sched-auto-trash-days').val(),
				safe_mode: $('#mcs-safe-mode').prop('checked') ? 1 : 0,
				similarity_threshold: $('#mcs-dup-threshold').val(),
			}).done(function (response) {
				setButtonLoading($btn, false);
				if (response.success) {
					showToast(mcsData.i18n.settingsSaved, 'success');
				}
			}).fail(function () {
				setButtonLoading($btn, false);
			});
		});

		// Threshold slider display.
		$('#mcs-dup-threshold').on('input', function () {
			$('#mcs-dup-threshold-val').text($(this).val());
		});

		// Initialize keyboard shortcuts.
		initKeyboardShortcuts();

		// Initialize shift+click range select
		initRangeSelect();

		// Sticky bulk bar shadow on scroll
		if ('IntersectionObserver' in window) {
			$('.mcs-bulk-bar').each(function () {
				var bar = this;
				var sentinel = document.createElement('div');
				sentinel.style.height = '1px';
				sentinel.style.marginBottom = '-1px';
				bar.parentNode.insertBefore(sentinel, bar);

				var observer = new IntersectionObserver(function (entries) {
					$(bar).toggleClass('mcs-stuck', !entries[0].isIntersecting);
				}, { threshold: [1] });
				observer.observe(sentinel);
			});
		}
	}

	// Boot when DOM is ready.
	$(document).ready(init);
})(jQuery);
