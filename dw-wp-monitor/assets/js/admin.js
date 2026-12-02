(function () {
	'use strict';

	if (typeof dwWpm === 'undefined') {
		return;
	}

	function showToast(message, type) {
		var container = document.getElementById('dw-wpm-toast-container');
		if (!container) {
			return;
		}
		var el = document.createElement('div');
		el.className = 'dw-toast is-' + (type || 'info');
		el.textContent = message;
		container.appendChild(el);
		setTimeout(function () {
			if (el.parentNode) {
				el.parentNode.removeChild(el);
			}
		}, 4500);
	}

	function ajaxPost(action, data) {
		var body = new URLSearchParams();
		body.append('action', action);
		body.append('nonce', dwWpm.nonce);
		Object.keys(data || {}).forEach(function (key) {
			body.append(key, data[key]);
		});

		return fetch(dwWpm.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		}).then(function (resp) {
			return resp.json();
		});
	}

	function setBtnBusy(btn, busyText) {
		btn.dataset.origText = btn.textContent;
		btn.disabled = true;
		btn.textContent = busyText;
	}

	function resetBtn(btn) {
		btn.disabled = false;
		if (btn.dataset.origText) {
			btn.textContent = btn.dataset.origText;
		}
	}

	// Group filter tabs on Dashboard
	document.querySelectorAll('.dw-filter-tab').forEach(function (tab) {
		tab.addEventListener('click', function () {
			var target = tab.dataset.group;
			document.querySelectorAll('.dw-filter-tab').forEach(function (t) {
				t.classList.remove('is-active');
			});
			tab.classList.add('is-active');

			document.querySelectorAll('.dw-wpm-group-section').forEach(function (sec) {
				if (target === 'all' || sec.dataset.groupSection === target) {
					sec.style.display = '';
				} else {
					sec.style.display = 'none';
				}
			});
		});
	});

	// Delegated single-site actions
	document.addEventListener('click', function (e) {
		var btn;

		// Test connection
		btn = e.target.closest('.dw-action-test');
		if (btn) {
			setBtnBusy(btn, 'Testing...');
			ajaxPost('dw_wpm_test_connection', { site_id: btn.dataset.siteId })
				.then(function (res) {
					showToast(res.data && res.data.message ? res.data.message : 'Done', res.success ? 'success' : 'error');
				})
				.catch(function () {
					showToast('Request failed.', 'error');
				})
				.finally(function () {
					resetBtn(btn);
				});
			return;
		}

		// Sync single site
		btn = e.target.closest('.dw-action-sync');
		if (btn) {
			setBtnBusy(btn, 'Syncing...');
			ajaxPost('dw_wpm_sync_site', { site_id: btn.dataset.siteId })
				.then(function (res) {
					showToast(res.data && res.data.message ? res.data.message : 'Synced', res.success ? 'success' : 'error');
					if (res.success) {
						setTimeout(function () { window.location.reload(); }, 900);
					}
				})
				.catch(function () {
					showToast('Sync request failed.', 'error');
				})
				.finally(function () {
					resetBtn(btn);
				});
			return;
		}

		// Ping single site
		btn = e.target.closest('.dw-action-ping');
		if (btn) {
			setBtnBusy(btn, 'Pinging...');
			ajaxPost('dw_wpm_ping_site', { site_id: btn.dataset.siteId })
				.then(function (res) {
					showToast(res.data && res.data.message ? res.data.message : 'Pinged', res.success ? 'success' : 'error');
					if (res.success) {
						setTimeout(function () { window.location.reload(); }, 900);
					}
				})
				.catch(function () {
					showToast('Ping request failed.', 'error');
				})
				.finally(function () {
					resetBtn(btn);
				});
			return;
		}

		// Run PageSpeed single site
		btn = e.target.closest('.dw-action-pagespeed');
		if (btn) {
			setBtnBusy(btn, 'Scanning...');
			showToast('Running Google PageSpeed Insights (this takes 15-30s)...', 'info');
			ajaxPost('dw_wpm_run_pagespeed', { site_id: btn.dataset.siteId })
				.then(function (res) {
					showToast(res.data && res.data.message ? res.data.message : 'Complete', res.success ? 'success' : 'error');
					if (res.success) {
						setTimeout(function () { window.location.reload(); }, 1200);
					}
				})
				.catch(function () {
					showToast('PageSpeed scan failed.', 'error');
				})
				.finally(function () {
					resetBtn(btn);
				});
			return;
		}

		// Dismiss PageSpeed flag
		btn = e.target.closest('.dw-action-dismiss-ps');
		if (btn) {
			setBtnBusy(btn, 'Dismissing...');
			ajaxPost('dw_wpm_dismiss_ps_flag', { site_id: btn.dataset.siteId })
				.then(function (res) {
					if (res.success) {
						window.location.reload();
					} else {
						showToast('Could not dismiss flag.', 'error');
						resetBtn(btn);
					}
				});
			return;
		}

		// Update single plugin
		btn = e.target.closest('.dw-action-update-plugin');
		if (btn) {
			var pluginName = btn.dataset.pluginName || btn.dataset.plugin;
			if (!window.confirm('Update "' + pluginName + '" on this site now?')) {
				return;
			}
			setBtnBusy(btn, 'Updating...');
			ajaxPost('dw_wpm_update_plugin', {
				site_id: btn.dataset.siteId,
				plugin: btn.dataset.plugin
			})
				.then(function (res) {
					showToast(res.data && res.data.message ? res.data.message : 'Done', res.success ? 'success' : 'error');
					if (res.success) {
						setTimeout(function () { window.location.reload(); }, 1000);
					} else {
						resetBtn(btn);
					}
				})
				.catch(function () {
					showToast('Update request failed.', 'error');
					resetBtn(btn);
				});
			return;
		}

		// Send Monthly Client PDF Report now
		btn = e.target.closest('.dw-action-send-report');
		if (btn) {
			var period = btn.dataset.period || 'last_month';
			var periodText = period === 'current_month' ? 'this month (MTD)' : 'last month';
			if (!window.confirm('Email the 1-page PDF report for ' + periodText + ' to the configured client recipient(s) now?')) {
				return;
			}
			setBtnBusy(btn, 'Sending PDF...');
			ajaxPost('dw_wpm_send_report', {
				site_id: btn.dataset.siteId,
				period: period
			})
				.then(function (res) {
					showToast(res.data && res.data.message ? res.data.message : 'Done', res.success ? 'success' : 'error');
					if (res.success) {
						setTimeout(function () { window.location.reload(); }, 1100);
					} else {
						resetBtn(btn);
					}
				})
				.catch(function () {
					showToast('Failed to send monthly report.', 'error');
					resetBtn(btn);
				});
			return;
		}

		// Update single theme
		btn = e.target.closest('.dw-action-update-theme');
		if (btn) {
			var themeName = btn.dataset.themeName || btn.dataset.stylesheet;
			if (!window.confirm('Update theme "' + themeName + '" on this site now?')) {
				return;
			}
			setBtnBusy(btn, 'Updating...');
			ajaxPost('dw_wpm_update_theme', {
				site_id: btn.dataset.siteId,
				stylesheet: btn.dataset.stylesheet
			})
				.then(function (res) {
					showToast(res.data && res.data.message ? res.data.message : 'Done', res.success ? 'success' : 'error');
					if (res.success) {
						setTimeout(function () { window.location.reload(); }, 1000);
					} else {
						resetBtn(btn);
					}
				})
				.catch(function () {
					showToast('Theme update request failed.', 'error');
					resetBtn(btn);
				});
		}
	});

	// Sequential "Update All Outdated Plugins" runner on Site Detail
	var updateAllBtn = document.getElementById('dw-wpm-update-all-plugins');
	if (updateAllBtn) {
		updateAllBtn.addEventListener('click', function () {
			var buttons = Array.prototype.slice.call(document.querySelectorAll('.dw-action-update-plugin'));
			if (!buttons.length) {
				return;
			}
			if (!window.confirm('Sequentially update all ' + buttons.length + ' outdated plugin(s) on this site?')) {
				return;
			}

			var logBox = document.getElementById('dw-wpm-update-log');
			if (logBox) {
				logBox.style.display = 'block';
				logBox.innerHTML = '';
			}

			function appendLog(text, cls) {
				if (!logBox) {
					return;
				}
				var line = document.createElement('div');
				if (cls) {
					line.className = cls;
				}
				line.textContent = text;
				logBox.appendChild(line);
				logBox.scrollTop = logBox.scrollHeight;
			}

			setBtnBusy(updateAllBtn, 'Updating...');
			var siteId = updateAllBtn.dataset.siteId;

			var chain = Promise.resolve();
			buttons.forEach(function (b, idx) {
				chain = chain.then(function () {
					var name = b.dataset.pluginName || b.dataset.plugin;
					appendLog('[' + (idx + 1) + '/' + buttons.length + '] Updating ' + name + '...');
					setBtnBusy(b, 'Updating...');
					return ajaxPost('dw_wpm_update_plugin', {
						site_id: siteId,
						plugin: b.dataset.plugin
					})
						.then(function (res) {
							if (res.success) {
								appendLog('  OK: ' + (res.data && res.data.message ? res.data.message : 'Updated'), 'is-ok');
								b.textContent = 'Updated';
							} else {
								appendLog('  ERROR: ' + (res.data && res.data.message ? res.data.message : 'Failed'), 'is-err');
								resetBtn(b);
							}
						})
						.catch(function () {
							appendLog('  ERROR: Network/timeout error', 'is-err');
							resetBtn(b);
						});
				});
			});

			chain.then(function () {
				appendLog('All plugin updates finished. Reloading...');
				setTimeout(function () { window.location.reload(); }, 1500);
			});
		});
	}

	// Sequential "Update All Outdated Themes" runner on Site Detail
	var updateAllThemesBtn = document.getElementById('dw-wpm-update-all-themes');
	if (updateAllThemesBtn) {
		updateAllThemesBtn.addEventListener('click', function () {
			var buttons = Array.prototype.slice.call(document.querySelectorAll('.dw-action-update-theme'));
			if (!buttons.length) {
				return;
			}
			if (!window.confirm('Sequentially update all ' + buttons.length + ' outdated theme(s) on this site?')) {
				return;
			}

			var logBox = document.getElementById('dw-wpm-theme-update-log');
			if (logBox) {
				logBox.style.display = 'block';
				logBox.innerHTML = '';
			}

			function appendLog(text, cls) {
				if (!logBox) {
					return;
				}
				var line = document.createElement('div');
				if (cls) {
					line.className = cls;
				}
				line.textContent = text;
				logBox.appendChild(line);
				logBox.scrollTop = logBox.scrollHeight;
			}

			setBtnBusy(updateAllThemesBtn, 'Updating...');
			var siteId = updateAllThemesBtn.dataset.siteId;

			var chain = Promise.resolve();
			buttons.forEach(function (b, idx) {
				chain = chain.then(function () {
					var name = b.dataset.themeName || b.dataset.stylesheet;
					appendLog('[' + (idx + 1) + '/' + buttons.length + '] Updating theme ' + name + '...');
					setBtnBusy(b, 'Updating...');
					return ajaxPost('dw_wpm_update_theme', {
						site_id: siteId,
						stylesheet: b.dataset.stylesheet
					})
						.then(function (res) {
							if (res.success) {
								appendLog('  OK: ' + (res.data && res.data.message ? res.data.message : 'Updated'), 'is-ok');
								b.textContent = 'Updated';
							} else {
								appendLog('  ERROR: ' + (res.data && res.data.message ? res.data.message : 'Failed'), 'is-err');
								resetBtn(b);
							}
						})
						.catch(function () {
							appendLog('  ERROR: Network/timeout error', 'is-err');
							resetBtn(b);
						});
				});
			});

			chain.then(function () {
				appendLog('All theme updates finished. Reloading...');
				setTimeout(function () { window.location.reload(); }, 1500);
			});
		});
	}

	// Dashboard "Sync All Sites" and "Ping All Now" sequential runners
	function runBatchAction(btnId, actionName, label) {
		var trigger = document.getElementById(btnId);
		if (!trigger) {
			return;
		}
		trigger.addEventListener('click', function () {
			var rows = Array.prototype.slice.call(document.querySelectorAll('.dw-site-row:not(.is-paused)'));
			if (!rows.length) {
				showToast('No active sites to process.', 'info');
				return;
			}
			setBtnBusy(trigger, label + ' (0/' + rows.length + ')...');
			var chain = Promise.resolve();
			rows.forEach(function (row, idx) {
				chain = chain.then(function () {
					trigger.textContent = label + ' (' + (idx + 1) + '/' + rows.length + ')...';
					return ajaxPost(actionName, { site_id: row.dataset.siteId }).catch(function () {});
				});
			});
			chain.then(function () {
				showToast(label + ' complete for ' + rows.length + ' site(s).', 'success');
				setTimeout(function () { window.location.reload(); }, 900);
			});
		});
	}

	runBatchAction('dw-wpm-sync-all', 'dw_wpm_sync_site', 'Syncing');
	runBatchAction('dw-wpm-ping-all', 'dw_wpm_ping_site', 'Pinging');

	// Settings "Send Test Email"
	var testEmailBtn = document.getElementById('dw-wpm-send-test-email');
	if (testEmailBtn) {
		testEmailBtn.addEventListener('click', function () {
			setBtnBusy(testEmailBtn, 'Sending...');
			ajaxPost('dw_wpm_send_test_email', {})
				.then(function (res) {
					showToast(res.data && res.data.message ? res.data.message : 'Done', res.success ? 'success' : 'error');
				})
				.catch(function () {
					showToast('Failed to send test email.', 'error');
				})
				.finally(function () {
					resetBtn(testEmailBtn);
				});
		});
	}
})();
