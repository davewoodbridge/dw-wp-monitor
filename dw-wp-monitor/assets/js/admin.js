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

		// Create Backup Now
		btn = e.target.closest('.dw-action-run-backup');
		if (btn) {
			var bSiteName = btn.dataset.siteName || 'this site';
			setBtnBusy(btn, 'Backing up...');
			showToast('Creating on-server backup on ' + bSiteName + '...', 'info');
			ajaxPost('dw_wpm_run_backup', { site_id: btn.dataset.siteId })
				.then(function (res) {
					showToast(res.data && res.data.message ? res.data.message : 'Done', res.success ? 'success' : 'error');
					if (res.success) {
						loadBackupsList(btn.dataset.siteId);
					}
				})
				.catch(function () {
					showToast('Backup request failed or timed out.', 'error');
				})
				.finally(function () {
					resetBtn(btn);
				});
			return;
		}

		// Refresh Backups List
		btn = e.target.closest('.dw-action-refresh-backups');
		if (btn) {
			loadBackupsList(btn.dataset.siteId);
			return;
		}

		// Refresh Off-Site Snapshots List
		btn = e.target.closest('.dw-action-refresh-offsite');
		if (btn) {
			loadOffsiteList(btn.dataset.siteId);
			return;
		}

		// Run Off-Site Full Backup (step-by-step live progress)
		btn = e.target.closest('.dw-action-run-offsite');
		if (btn) {
			var oSiteId = btn.dataset.siteId;
			var oSiteName = btn.dataset.siteName || 'this site';
			var logBox = document.getElementById('dw-wpm-offsite-log');
			if (logBox) {
				logBox.style.display = 'block';
				logBox.innerHTML = '';
			}
			function oLog(text, cls) {
				if (!logBox) return;
				var d = document.createElement('div');
				if (cls) d.className = cls;
				d.textContent = text;
				logBox.appendChild(d);
				logBox.scrollTop = logBox.scrollHeight;
			}

			setBtnBusy(btn, 'Initializing...');
			oLog('Scanning ' + oSiteName + ' and preparing chunked off-site backup plan...');

			ajaxPost('dw_wpm_offsite_start', { site_id: oSiteId })
				.then(function (initRes) {
					if (!initRes.success) {
						throw new Error(initRes.data && initRes.data.message ? initRes.data.message : 'Init failed.');
					}
					var total = initRes.data.total_steps || 1;
					oLog('Plan ready (' + total + ' parts). Starting direct stream uploads to R2/B2...', 'is-ok');

					function runNext() {
						return ajaxPost('dw_wpm_offsite_step', { site_id: oSiteId })
							.then(function (stepRes) {
								if (!stepRes.success) {
									throw new Error(stepRes.data && stepRes.data.message ? stepRes.data.message : 'Step failed.');
								}
								var d = stepRes.data;
								btn.textContent = 'Uploading (' + d.completed_steps + '/' + d.total_steps + ')...';
								if (d.done) {
									oLog('COMPLETE: Snapshot ' + d.snapshot_id + ' (' + d.total_size_text + ', ' + d.parts_count + ' parts) saved off-site!', 'is-ok');
									showToast('Off-site full backup complete (' + d.total_size_text + ')!', 'success');
									resetBtn(btn);
									loadOffsiteList(oSiteId);
									return;
								}
								oLog('  [' + d.completed_steps + '/' + d.total_steps + '] Uploaded ' + d.completed_label + ' (' + d.completed_size + '). Next: ' + d.next_label + '...', 'is-ok');
								return runNext();
							});
					}
					return runNext();
				})
				.catch(function (err) {
					oLog('ERROR: ' + (err && err.message ? err.message : 'Backup failed.'), 'is-err');
					showToast(err && err.message ? err.message : 'Off-site backup failed.', 'error');
					resetBtn(btn);
				});
			return;
		}

		// Generate & Download single-file dw-restore.php with one-time PIN
		btn = e.target.closest('.dw-action-generate-restore');
		if (btn) {
			var rSiteId = btn.dataset.siteId;
			var snapId = btn.dataset.snapshotId;
			setBtnBusy(btn, 'Generating...');
			ajaxPost('dw_wpm_generate_restore', { site_id: rSiteId, snapshot_id: snapId })
				.then(function (res) {
					if (!res.success) {
						showToast(res.data && res.data.message ? res.data.message : 'Failed to generate restore script.', 'error');
						return;
					}
					var pinBox = document.getElementById('dw-wpm-restore-pin-box');
					if (pinBox) {
						pinBox.style.display = 'flex';
						pinBox.innerHTML = '<div><strong>Restore Script Ready:</strong> Upload <code></code> to your target webroot and enter PIN <strong style="font-size:15px;letter-spacing:1px;"></strong> (valid until <span></span>).</div>';
						pinBox.querySelector('code').textContent = res.data.filename;
						pinBox.querySelectorAll('strong')[1].textContent = res.data.pin;
						pinBox.querySelector('span').textContent = res.data.expires_utc;
					}
					showToast('Restore script generated! Downloading ' + res.data.filename + '...', 'success');
					window.location.href = res.data.download_url;
				})
				.catch(function () {
					showToast('Failed to generate restore script.', 'error');
				})
				.finally(function () {
					resetBtn(btn);
				});
			return;
		}

		// Delete an off-site snapshot
		btn = e.target.closest('.dw-action-delete-offsite');
		if (btn) {
			var dSnapId = btn.dataset.snapshotId;
			if (!window.confirm('Permanently delete off-site snapshot "' + dSnapId + '" from your cloud bucket?')) {
				return;
			}
			setBtnBusy(btn, 'Deleting...');
			ajaxPost('dw_wpm_offsite_delete', { site_id: btn.dataset.siteId, snapshot_id: dSnapId })
				.then(function (res) {
					showToast(res.data && res.data.message ? res.data.message : 'Deleted', res.success ? 'success' : 'error');
					if (res.success) {
						loadOffsiteList(btn.dataset.siteId);
					} else {
						resetBtn(btn);
					}
				})
				.catch(function () {
					showToast('Failed to delete off-site snapshot.', 'error');
					resetBtn(btn);
				});
			return;
		}

		// Delete a specific backup snapshot
		btn = e.target.closest('.dw-action-delete-backup');
		if (btn) {
			var fname = btn.dataset.filename;
			if (!window.confirm('Delete backup "' + fname + '" from the remote server?')) {
				return;
			}
			setBtnBusy(btn, 'Deleting...');
			ajaxPost('dw_wpm_delete_backup', { site_id: btn.dataset.siteId, filename: fname })
				.then(function (res) {
					showToast(res.data && res.data.message ? res.data.message : 'Deleted', res.success ? 'success' : 'error');
					if (res.success) {
						loadBackupsList(btn.dataset.siteId);
					} else {
						resetBtn(btn);
					}
				})
				.catch(function () {
					showToast('Failed to delete backup.', 'error');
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

		// Update all plugins & themes for a site directly from Dashboard
		btn = e.target.closest('.dw-action-update-site-all');
		if (btn) {
			var siteId = btn.dataset.siteId;
			var siteName = btn.dataset.siteName || 'this site';
			var plugins = [];
			var themes = [];
			try { plugins = JSON.parse(btn.dataset.plugins || '[]'); } catch (err) { plugins = []; }
			try { themes = JSON.parse(btn.dataset.themes || '[]'); } catch (err) { themes = []; }

			var queue = [];
			plugins.forEach(function (p) { queue.push({ kind: 'plugin', id: p.file, name: p.name }); });
			themes.forEach(function (t) { queue.push({ kind: 'theme', id: t.stylesheet, name: t.name }); });

			if (!queue.length) {
				showToast('No pending updates for ' + siteName + '.', 'info');
				return;
			}

			var confirmLines = ['Update ' + queue.length + ' item(s) on ' + siteName + '?'];
			if (dwWpm.backupBeforeUpdate) {
				confirmLines.push('\n(A fresh DB + Themes + Config backup will be created first.)');
			}
			if (plugins.length) {
				confirmLines.push('\nPlugins (' + plugins.length + '): ' + plugins.map(function (p) { return p.name; }).join(', '));
			}
			if (themes.length) {
				confirmLines.push('\nThemes (' + themes.length + '): ' + themes.map(function (t) { return t.name; }).join(', '));
			}
			if (!window.confirm(confirmLines.join(''))) {
				return;
			}

			setBtnBusy(btn, dwWpm.backupBeforeUpdate ? 'Backing up...' : ('Updating (0/' + queue.length + ')...'));
			var succeeded = 0;
			var failed = 0;
			var halted = false;

			var chain = Promise.resolve();
			if (dwWpm.backupBeforeUpdate) {
				chain = chain.then(function () {
					return ajaxPost('dw_wpm_run_backup', { site_id: siteId })
						.then(function (res) {
							if (res.success) {
								showToast(res.data && res.data.message ? res.data.message : 'Pre-update backup created.', 'info');
							} else {
								halted = true;
								showToast('HALTED: Pre-update backup failed — ' + (res.data && res.data.message ? res.data.message : 'Error'), 'error');
							}
						})
						.catch(function () {
							halted = true;
							showToast('HALTED: Pre-update backup request failed.', 'error');
						});
				});
			}
			queue.forEach(function (item, idx) {
				chain = chain.then(function () {
					if (halted) {
						return;
					}
					btn.textContent = 'Updating (' + (idx + 1) + '/' + queue.length + ')...';
					var action = item.kind === 'theme' ? 'dw_wpm_update_theme' : 'dw_wpm_update_plugin';
					var payload = { site_id: siteId };
					if (item.kind === 'theme') {
						payload.stylesheet = item.id;
					} else {
						payload.plugin = item.id;
					}

					return ajaxPost(action, payload)
						.then(function (res) {
							if (res.success) {
								succeeded++;
								if (res.data && res.data.healthy === false) {
									halted = true;
									showToast('HALTED on ' + siteName + ': ' + item.name + ' updated, but post-update health check failed!', 'error');
								}
							} else {
								failed++;
								showToast('Failed updating ' + item.name + ': ' + (res.data && res.data.message ? res.data.message : 'Error'), 'error');
							}
						})
						.catch(function () {
							failed++;
							showToast('Request failed while updating ' + item.name + '.', 'error');
						});
				});
			});

			chain.then(function () {
				if (!halted) {
					var summary = 'Updated ' + succeeded + ' of ' + queue.length + ' item(s) on ' + siteName + (failed ? ' (' + failed + ' failed).' : '.');
					showToast(summary, failed ? 'error' : 'success');
				}
				setTimeout(function () { window.location.reload(); }, halted ? 2500 : 1100);
			});
			return;
		}

		// Update WordPress Core (separate explicit action with optional pre-update backup)
		btn = e.target.closest('.dw-action-update-core');
		if (btn) {
			var cSiteId = btn.dataset.siteId;
			var cSiteName = btn.dataset.siteName || 'this site';
			var cCur = btn.dataset.currentVer || '?';
			var cNew = btn.dataset.targetVer || 'latest';
			var msg = 'Update WordPress Core on ' + cSiteName + ' from ' + cCur + ' to ' + cNew + '?\n\nRecommended: update plugins/themes first and verify you have a fresh backup.';
			if (dwWpm.backupBeforeUpdate) {
				msg += '\n(A fresh DB + Themes + Config backup will be created automatically first.)';
			}
			if (!window.confirm(msg)) {
				return;
			}

			setBtnBusy(btn, dwWpm.backupBeforeUpdate ? 'Backing up...' : 'Updating WordPress Core...');
			var coreChain = Promise.resolve(true);

			if (dwWpm.backupBeforeUpdate) {
				coreChain = coreChain.then(function () {
					return ajaxPost('dw_wpm_run_backup', { site_id: cSiteId })
						.then(function (res) {
							if (res.success) {
								showToast(res.data && res.data.message ? res.data.message : 'Pre-update backup created.', 'info');
								return true;
							}
							showToast('HALTED: Pre-update backup failed — ' + (res.data && res.data.message ? res.data.message : 'Error'), 'error');
							return false;
						})
						.catch(function () {
							showToast('HALTED: Pre-update backup request failed.', 'error');
							return false;
						});
				});
			}

			coreChain.then(function (okToProceed) {
				if (!okToProceed) {
					resetBtn(btn);
					return;
				}
				btn.textContent = 'Updating WordPress Core...';
				showToast('Updating WordPress Core on ' + cSiteName + ' (this may take 15-45s)...', 'info');
				ajaxPost('dw_wpm_update_core', { site_id: cSiteId })
					.then(function (res) {
						showToast(res.data && res.data.message ? res.data.message : 'Done', res.success ? 'success' : 'error');
						if (res.success) {
							setTimeout(function () { window.location.reload(); }, 1400);
						} else {
							resetBtn(btn);
						}
					})
					.catch(function () {
						showToast('WordPress core update request failed or timed out.', 'error');
						resetBtn(btn);
					});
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
	function runBatchAction(btnId, actionName, label, rowSelector) {
		var trigger = document.getElementById(btnId);
		if (!trigger) {
			return;
		}
		trigger.addEventListener('click', function () {
			var rows = Array.prototype.slice.call(document.querySelectorAll(rowSelector));
			if (!rows.length) {
				showToast('No sites enabled for ' + label.toLowerCase() + '.', 'info');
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

	runBatchAction('dw-wpm-sync-all', 'dw_wpm_sync_site', 'Syncing', '.dw-site-row[data-monitor-sync="1"]');
	runBatchAction('dw-wpm-ping-all', 'dw_wpm_ping_site', 'Pinging', '.dw-site-row[data-monitor-uptime="1"]');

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

	// Load on-server backups list on Site Detail page
	function loadBackupsList(siteId) {
		var container = document.getElementById('dw-wpm-backups-list');
		var storageEl = document.getElementById('dw-wpm-backup-storage');
		if (!container || !siteId) {
			return;
		}
		container.innerHTML = '<p class="dw-muted" style="margin:0;">Loading on-server backups...</p>';

		ajaxPost('dw_wpm_list_backups', { site_id: siteId })
			.then(function (res) {
				if (!res.success) {
					if (storageEl) {
						storageEl.textContent = 'Unavailable';
					}
					container.innerHTML = '<p class="dw-muted" style="margin:0;">' + (res.data && res.data.message ? res.data.message : 'Could not load backups.') + '</p>';
					return;
				}
				if (storageEl) {
					storageEl.innerHTML = res.data.above_webroot
						? '<span class="dw-badge dw-badge-green">Above Webroot (Private)</span>'
						: '<span class="dw-badge dw-badge-amber">Protected wp-content Folder</span>';
				}
				var list = res.data.backups || [];
				if (!list.length) {
					container.innerHTML = '<p class="dw-muted" style="margin:0;">No backups stored on this server yet. Click "Create Backup Now" to take your first snapshot.</p>';
					return;
				}
				var table = document.createElement('table');
				table.className = 'dw-wpm-table';
				table.innerHTML = '<thead><tr><th>Snapshot File</th><th>Created (UTC)</th><th>Size</th><th class="dw-col-actions">Actions</th></tr></thead><tbody></tbody>';
				var tbody = table.querySelector('tbody');
				list.forEach(function (b) {
					var tr = document.createElement('tr');
					var td1 = document.createElement('td');
					td1.innerHTML = '<code></code>';
					td1.querySelector('code').textContent = b.filename;

					var td2 = document.createElement('td');
					td2.textContent = b.created_at;

					var td3 = document.createElement('td');
					td3.textContent = b.size_human;

					var td4 = document.createElement('td');
					td4.className = 'dw-col-actions';

					var dl = document.createElement('a');
					dl.className = 'button button-small';
					dl.href = b.download_url;
					dl.textContent = 'Download';
					td4.appendChild(dl);

					var del = document.createElement('button');
					del.type = 'button';
					del.className = 'button button-small button-link-delete dw-action-delete-backup';
					del.dataset.siteId = siteId;
					del.dataset.filename = b.filename;
					del.textContent = 'Delete';
					td4.appendChild(del);

					tr.appendChild(td1);
					tr.appendChild(td2);
					tr.appendChild(td3);
					tr.appendChild(td4);
					tbody.appendChild(tr);
				});
				container.innerHTML = '';
				container.appendChild(table);
			})
			.catch(function () {
				container.innerHTML = '<p class="dw-muted" style="margin:0;">Could not load backups from remote site.</p>';
			});
	}

	var backupsCard = document.getElementById('backups');
	if (backupsCard && backupsCard.dataset.backupsSiteId) {
		loadBackupsList(backupsCard.dataset.backupsSiteId);
	}

	// Settings "Test Bucket Connection" (R2 / B2 / S3)
	var testS3Btn = document.getElementById('dw-wpm-test-s3');
	if (testS3Btn) {
		testS3Btn.addEventListener('click', function () {
			setBtnBusy(testS3Btn, 'Testing...');
			ajaxPost('dw_wpm_test_s3', {})
				.then(function (res) {
					showToast(res.data && res.data.message ? res.data.message : 'Done', res.success ? 'success' : 'error');
				})
				.catch(function () {
					showToast('Bucket connection test failed.', 'error');
				})
				.finally(function () {
					resetBtn(testS3Btn);
				});
		});
	}

	// Settings S3 Storage Usage meter loader & refresh
	function refreshS3Usage(force, btn) {
		var summaryEl = document.getElementById('dw-s3-usage-summary');
		var barEl = document.getElementById('dw-s3-bar-fill');
		var metaEl = document.getElementById('dw-s3-usage-meta');
		if (!summaryEl || !barEl || !metaEl) {
			return;
		}
		if (btn) {
			setBtnBusy(btn, 'Refreshing...');
		}
		ajaxPost('dw_wpm_s3_usage', { force: force ? '1' : '0' })
			.then(function (res) {
				if (!res.success || !res.data || !res.data.usage) {
					summaryEl.textContent = res.data && res.data.message ? res.data.message : 'Could not fetch usage.';
					return;
				}
				var u = res.data.usage;
				var warnGb = parseFloat(res.data.warn_gb || 8.0);
				var pct = Math.min(100, parseFloat(u.percent_used || 0));
				summaryEl.innerHTML = '<strong></strong> ' + ' / ' + parseFloat(u.limit_gb).toFixed(1) + ' GB (' + parseFloat(u.percent_used).toFixed(1) + '% · ' + u.object_count + ' files)';
				summaryEl.querySelector('strong').textContent = u.total_human;

				barEl.style.width = pct + '%';
				barEl.className = 'dw-s3-bar-fill ' + (parseFloat(u.total_gb) >= warnGb ? (pct >= 95 ? 'is-red' : 'is-amber') : 'is-green');

				var metaText = 'Last checked: ' + u.checked_at + ' UTC';
				if (u.by_site && u.by_site.length) {
					var parts = u.by_site.slice(0, 6).map(function (s) { return s.prefix + ': ' + s.size_human; });
					metaText += ' · ' + parts.join(' · ');
				}
				metaEl.textContent = metaText;
				if (force) {
					showToast('Storage usage refreshed: ' + u.total_human + ' (' + parseFloat(u.percent_used).toFixed(1) + '%)', 'success');
				}
			})
			.catch(function () {
				summaryEl.textContent = 'Failed to fetch bucket usage.';
			})
			.finally(function () {
				if (btn) {
					resetBtn(btn);
				}
			});
	}

	var refreshS3Btn = document.getElementById('dw-wpm-refresh-s3-usage');
	if (refreshS3Btn) {
		refreshS3Btn.addEventListener('click', function () {
			refreshS3Usage(true, refreshS3Btn);
		});
	}
	var s3UsageBox = document.getElementById('dw-wpm-s3-usage-box');
	if (s3UsageBox && s3UsageBox.dataset.autoload === '1') {
		refreshS3Usage(false, null);
	}

	// Load off-site snapshots list on Site Detail page
	function loadOffsiteList(siteId) {
		var container = document.getElementById('dw-wpm-offsite-list');
		if (!container || !siteId) {
			return;
		}
		container.innerHTML = '<p class="dw-muted" style="margin:0;">Loading off-site snapshots...</p>';

		ajaxPost('dw_wpm_offsite_list', { site_id: siteId })
			.then(function (res) {
				if (!res.success) {
					container.innerHTML = '<p class="dw-muted" style="margin:0;">' + (res.data && res.data.message ? res.data.message : 'Could not load off-site snapshots.') + '</p>';
					return;
				}
				var list = res.data.snapshots || [];
				if (!list.length) {
					container.innerHTML = '<p class="dw-muted" style="margin:0;">No off-site full backups stored for this site yet. Click "Run Full Backup Now" to create your first disaster-recovery snapshot.</p>';
					return;
				}
				var table = document.createElement('table');
				table.className = 'dw-wpm-table';
				table.innerHTML = '<thead><tr><th>Snapshot</th><th>Completed (UTC)</th><th>Parts</th><th>Total Size</th><th class="dw-col-actions">Actions</th></tr></thead><tbody></tbody>';
				var tbody = table.querySelector('tbody');
				list.forEach(function (s) {
					var tr = document.createElement('tr');
					var td1 = document.createElement('td');
					td1.innerHTML = '<code></code>';
					td1.querySelector('code').textContent = s.snapshot_id;

					var td2 = document.createElement('td');
					td2.textContent = s.created_at;

					var td3 = document.createElement('td');
					td3.textContent = s.parts_count + ' file(s)';

					var td4 = document.createElement('td');
					td4.textContent = s.size_human;

					var td5 = document.createElement('td');
					td5.className = 'dw-col-actions';

					var dl = document.createElement('button');
					dl.type = 'button';
					dl.className = 'button button-small button-primary dw-action-generate-restore';
					dl.dataset.siteId = siteId;
					dl.dataset.snapshotId = s.snapshot_id;
					dl.textContent = 'Download dw-restore.php';
					td5.appendChild(dl);

					var del = document.createElement('button');
					del.type = 'button';
					del.className = 'button button-small button-link-delete dw-action-delete-offsite';
					del.dataset.siteId = siteId;
					del.dataset.snapshotId = s.snapshot_id;
					del.textContent = 'Delete';
					td5.appendChild(del);

					tr.appendChild(td1);
					tr.appendChild(td2);
					tr.appendChild(td3);
					tr.appendChild(td4);
					tr.appendChild(td5);
					tbody.appendChild(tr);
				});
				container.innerHTML = '';
				container.appendChild(table);
			})
			.catch(function () {
				container.innerHTML = '<p class="dw-muted" style="margin:0;">Could not load off-site snapshots.</p>';
			});
	}

	var offsiteCard = document.getElementById('offsite-backups');
	if (offsiteCard && offsiteCard.dataset.offsiteSiteId && offsiteCard.dataset.s3Ready === '1') {
		loadOffsiteList(offsiteCard.dataset.offsiteSiteId);
	}
})();
