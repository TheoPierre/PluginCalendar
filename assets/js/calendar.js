/**
 * Calendrier Maison — affichage public.
 * Bureau : FullCalendar (mois, semaine, liste) avec barre d'outils personnalisée.
 * Mobile (largeur du bloc < seuil) : mini-calendrier avec points + liste des événements du jour.
 */
(function () {
	'use strict';

	var pad = function (n) { return (n < 10 ? '0' : '') + n; };
	var ymd = function (d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); };
	var cap = function (s) { return s ? s.charAt(0).toUpperCase() + s.slice(1) : s; };
	var addDays = function (d, n) { var r = new Date(d.getFullYear(), d.getMonth(), d.getDate() + n); return r; };
	var startOfDay = function (d) { return new Date(d.getFullYear(), d.getMonth(), d.getDate()); };
	var sameDay = function (a, b) { return a.getFullYear() === b.getFullYear() && a.getMonth() === b.getMonth() && a.getDate() === b.getDate(); };

	var fmtMonthLong = new Intl.DateTimeFormat('fr-FR', { month: 'long' });
	var fmtMonthShort = new Intl.DateTimeFormat('fr-FR', { month: 'short' });
	var fmtMonthYear = new Intl.DateTimeFormat('fr-FR', { month: 'long', year: 'numeric' });
	var fmtFullDay = new Intl.DateTimeFormat('fr-FR', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
	var fmtNarrow = new Intl.DateTimeFormat('fr-FR', { weekday: 'narrow' });

	function parseLocal(str) {
		if (!str) { return null; }
		if (str instanceof Date) { return str; }
		var parts = String(str).split('T');
		var d = parts[0].split('-').map(Number);
		var t = parts[1] ? parts[1].split(':').map(Number) : [0, 0, 0];
		return new Date(d[0], d[1] - 1, d[2], t[0] || 0, t[1] || 0, t[2] || 0);
	}

	function el(tag, attrs, children) {
		var node = document.createElement(tag);
		if (attrs) {
			Object.keys(attrs).forEach(function (k) {
				if (k === 'class') { node.className = attrs[k]; }
				else if (k === 'text') { node.textContent = attrs[k]; }
				else if (k === 'html') { node.innerHTML = attrs[k]; }
				else if (k.indexOf('on') === 0) { node.addEventListener(k.slice(2), attrs[k]); }
				else if (attrs[k] !== null && attrs[k] !== undefined && attrs[k] !== false) { node.setAttribute(k, attrs[k]); }
			});
		}
		(children || []).forEach(function (c) { if (c) { node.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); } });
		return node;
	}

	var ICON_CAL = '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><rect x="3" y="4.5" width="18" height="16" rx="1.5"/><path d="M3 9h18M8 2.5v4M16 2.5v4"/><path d="M7 12.5h2M11 12.5h2M15 12.5h2M7 16h2M11 16h2M15 16h2" stroke-linecap="round"/></svg>';
	var ICON_CHEV = '<svg width="12" height="12" viewBox="0 0 12 12" aria-hidden="true"><path d="M2.5 4.5 6 8l3.5-3.5" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>';
	var ICON_PREV = '<svg width="18" height="18" viewBox="0 0 20 20" aria-hidden="true"><path d="M12.5 4 6.5 10l6 6" fill="none" stroke="currentColor" stroke-width="2"/></svg>';
	var ICON_NEXT = '<svg width="18" height="18" viewBox="0 0 20 20" aria-hidden="true"><path d="M7.5 4l6 6-6 6" fill="none" stroke="currentColor" stroke-width="2"/></svg>';

	function Calendar(root) {
		this.root = root;
		try {
			this.cfg = JSON.parse(root.getAttribute('data-pcal'));
		} catch (e) {
			return;
		}
		this.t = this.cfg.i18n;
		this.hidden = {};
		this.cache = {};
		this.mode = null;
		this.fc = null;
		this.mMonth = startOfDay(new Date());
		this.mMonth.setDate(1);
		this.mSelected = startOfDay(new Date());
		this.mShowMonth = false;
		this.build();
	}

	/* ---------- Données ---------- */

	Calendar.prototype.fetch = function (start, end) {
		var key = ymd(start) + '|' + ymd(end);
		if (this.cache[key]) { return this.cache[key]; }
		var url = this.cfg.restUrl + (this.cfg.restUrl.indexOf('?') === -1 ? '?' : '&') +
			'start=' + ymd(start) + '&end=' + ymd(end) +
			(this.cfg.categories.length ? '&categories=' + encodeURIComponent(this.cfg.categories.join(',')) : '');
		var self = this;
		var p = fetch(url, { credentials: 'omit', headers: { Accept: 'application/json' } })
			.then(function (r) { if (!r.ok) { throw new Error(r.status); } return r.json(); })
			.catch(function (err) { delete self.cache[key]; throw err; });
		this.cache[key] = p;
		return p;
	};

	Calendar.prototype.catKey = function (ev) {
		var cats = (ev.extendedProps && ev.extendedProps.categories) || [];
		return cats.length ? cats[0].slug : '__none';
	};

	Calendar.prototype.visible = function (list) {
		var self = this;
		return list.filter(function (ev) { return !self.hidden[self.catKey(ev)]; });
	};

	/* ---------- Formats ---------- */

	Calendar.prototype.time = function (d) {
		var h = d.getHours(), m = pad(d.getMinutes());
		switch (this.cfg.timeFormat) {
			case 'G\\hi': return h + 'h' + m;
			case 'g:i a': return ((h % 12) || 12) + ':' + m + (h < 12 ? ' am' : ' pm');
			default: return pad(h) + ':' + m;
		}
	};

	Calendar.prototype.range = function (start, end) {
		return this.time(start) + ' ' + this.t.to + ' ' + this.time(end || start);
	};

	/** Texte complet de la date pour la popup. */
	Calendar.prototype.when = function (ev) {
		var s = ev.start, e = ev.end || ev.start;
		if (ev.allDay) {
			var last = addDays(e, -1);
			if (last <= s) { return cap(fmtFullDay.format(s)) + ' · ' + this.t.allDay; }
			return cap(fmtFullDay.format(s)) + ' → ' + fmtFullDay.format(last);
		}
		if (sameDay(s, e)) { return cap(fmtFullDay.format(s)) + ' · ' + this.range(s, e); }
		return cap(fmtFullDay.format(s)) + ' ' + this.time(s) + ' → ' + fmtFullDay.format(e) + ' ' + this.time(e);
	};

	/** Objet simple à partir d'un événement JSON ou FullCalendar. */
	Calendar.prototype.plain = function (ev) {
		return {
			title: ev.title,
			start: parseLocal(ev.start),
			end: parseLocal(ev.end) || parseLocal(ev.start),
			allDay: !!ev.allDay,
			color: ev.backgroundColor || this.cfg.defaultColor,
			textColor: ev.textColor,
			props: ev.extendedProps || {}
		};
	};

	/* ---------- Construction ---------- */

	Calendar.prototype.build = function () {
		var self = this;
		this.root.innerHTML = '';
		this.root.classList.add('pcal-ready');

		this.legendEl = this.buildLegend();
		this.desktopEl = el('div', { class: 'pcal-desktop' });
		this.mobileEl = el('div', { class: 'pcal-mobile' });
		this.statusEl = el('div', { class: 'pcal-status', role: 'status', 'aria-live': 'polite' });
		this.root.appendChild(this.desktopEl);
		this.root.appendChild(this.mobileEl);
		if (this.legendEl) { this.root.appendChild(this.legendEl); }
		this.root.appendChild(this.statusEl);

		this.updateMode();
		if (window.ResizeObserver) {
			var timer;
			new ResizeObserver(function () {
				clearTimeout(timer);
				timer = setTimeout(function () { self.updateMode(); }, 120);
			}).observe(this.root);
		} else {
			window.addEventListener('resize', function () { self.updateMode(); });
		}

		document.addEventListener('click', function (e) {
			if (self.openPopover && !self.openPopover.contains(e.target) && !(self.openPopoverTrigger && self.openPopoverTrigger.contains(e.target))) {
				self.closePopover();
			}
		});
		document.addEventListener('keydown', function (e) {
			if (e.key === 'Escape') { self.closePopover(); self.closeModal(); }
		});
	};

	Calendar.prototype.updateMode = function () {
		var width = this.root.clientWidth || window.innerWidth;
		var mode = this.cfg.breakpoint && width < this.cfg.breakpoint ? 'mobile' : 'desktop';
		if (mode === this.mode) {
			if (mode === 'desktop' && this.fc) { this.fc.updateSize(); }
			return;
		}
		this.mode = mode;
		this.root.classList.toggle('pcal-is-mobile', mode === 'mobile');
		this.desktopEl.hidden = mode !== 'desktop';
		this.mobileEl.hidden = mode !== 'mobile';
		if (mode === 'desktop') {
			if (!this.fc) { this.buildDesktop(); } else { this.fc.updateSize(); }
		} else {
			this.renderMobile();
		}
	};

	Calendar.prototype.buildLegend = function () {
		var self = this;
		if (!this.cfg.legend || !this.cfg.legend.length) { return null; }
		var wrap = el('div', { class: 'pcal-legend', role: 'group', 'aria-label': 'Catégories' });
		this.cfg.legend.forEach(function (c) {
			var btn = el('button', {
				type: 'button', class: 'pcal-chip', 'aria-pressed': 'true',
				onclick: function () {
					self.hidden[c.slug] = !self.hidden[c.slug];
					btn.setAttribute('aria-pressed', self.hidden[c.slug] ? 'false' : 'true');
					btn.classList.toggle('is-off', !!self.hidden[c.slug]);
					self.refresh();
				}
			}, [el('span', { class: 'pcal-chip-dot', style: 'background:' + c.color }), c.name]);
			wrap.appendChild(btn);
		});
		return wrap;
	};

	Calendar.prototype.refresh = function () {
		if (this.fc) { this.fc.refetchEvents(); }
		if (this.mode === 'mobile') { this.renderMobile(); }
	};

	/* ---------- Sélecteur de mois ---------- */

	Calendar.prototype.closePopover = function () {
		if (this.openPopover) {
			this.openPopover.remove();
			if (this.openPopoverTrigger) { this.openPopoverTrigger.setAttribute('aria-expanded', 'false'); }
		}
		this.openPopover = null;
		this.openPopoverTrigger = null;
	};

	Calendar.prototype.togglePopover = function (trigger, content) {
		var wasOpen = this.openPopoverTrigger === trigger;
		this.closePopover();
		if (wasOpen) { return; }
		var pop = el('div', { class: 'pcal-popover' }, [content]);
		trigger.parentNode.appendChild(pop);
		trigger.setAttribute('aria-expanded', 'true');
		this.openPopover = pop;
		this.openPopoverTrigger = trigger;
		var first = pop.querySelector('button.is-current') || pop.querySelector('button');
		if (first) { first.focus(); }
	};

	Calendar.prototype.monthPicker = function (current, onPick) {
		var self = this;
		var year = current.getFullYear();
		var box = el('div', { class: 'pcal-picker' });
		var label = el('span', { class: 'pcal-picker-year', text: String(year) });
		var grid = el('div', { class: 'pcal-picker-grid' });
		var draw = function () {
			label.textContent = String(year);
			grid.innerHTML = '';
			for (var m = 0; m < 12; m++) {
				(function (m) {
					var isCur = m === current.getMonth() && year === current.getFullYear();
					grid.appendChild(el('button', {
						type: 'button', class: 'pcal-picker-month' + (isCur ? ' is-current' : ''),
						text: cap(fmtMonthShort.format(new Date(year, m, 1))).replace('.', ''),
						onclick: function () { self.closePopover(); onPick(year, m); }
					}));
				})(m);
			}
		};
		box.appendChild(el('div', { class: 'pcal-picker-head' }, [
			el('button', { type: 'button', class: 'pcal-icon-btn', 'aria-label': this.t.prev, html: ICON_PREV, onclick: function (e) { e.stopPropagation(); year--; draw(); } }),
			label,
			el('button', { type: 'button', class: 'pcal-icon-btn', 'aria-label': this.t.next, html: ICON_NEXT, onclick: function (e) { e.stopPropagation(); year++; draw(); } })
		]));
		box.appendChild(grid);
		draw();
		return box;
	};

	/* ---------- Bureau (FullCalendar) ---------- */

	Calendar.prototype.buildDesktop = function () {
		var self = this;
		var t = this.t;
		var views = { month: 'dayGridMonth', week: 'timeGridWeek', list: 'listMonth' };

		this.titleBtn = el('button', { type: 'button', class: 'pcal-title', 'aria-haspopup': 'true', 'aria-expanded': 'false', title: t.pickMonth });
		this.todayBtn = el('button', { type: 'button', class: 'pcal-today', text: t.today, onclick: function () { self.fc.today(); } });
		this.viewBtn = el('button', { type: 'button', class: 'pcal-icon-btn pcal-view-btn', 'aria-haspopup': 'true', 'aria-expanded': 'false', 'aria-label': t.views, title: t.views, html: ICON_CAL });

		var toolbar = el('div', { class: 'pcal-toolbar' }, [
			el('div', { class: 'pcal-toolbar-left' }, [
				el('button', { type: 'button', class: 'pcal-icon-btn', 'aria-label': t.prev, html: ICON_PREV, onclick: function () { self.fc.prev(); } }),
				el('button', { type: 'button', class: 'pcal-icon-btn', 'aria-label': t.next, html: ICON_NEXT, onclick: function () { self.fc.next(); } }),
				this.todayBtn,
				el('div', { class: 'pcal-pop-anchor' }, [this.titleBtn])
			]),
			el('div', { class: 'pcal-toolbar-right' }, [el('div', { class: 'pcal-pop-anchor pcal-pop-right' }, [this.viewBtn])])
		]);

		this.titleBtn.addEventListener('click', function () {
			self.togglePopover(self.titleBtn, self.monthPicker(self.fc.getDate(), function (y, m) {
				self.fc.gotoDate(new Date(y, m, 1));
			}));
		});
		this.viewBtn.addEventListener('click', function () {
			var menu = el('div', { class: 'pcal-view-menu', role: 'menu' });
			[['month', t.month], ['week', t.week], ['list', t.list]].forEach(function (v) {
				var active = self.fc.view.type === views[v[0]];
				menu.appendChild(el('button', {
					type: 'button', role: 'menuitemradio', 'aria-checked': active ? 'true' : 'false',
					class: active ? 'is-current' : '', text: v[1],
					onclick: function () { self.closePopover(); self.fc.changeView(views[v[0]]); }
				}));
			});
			self.togglePopover(self.viewBtn, menu);
		});

		var calEl = el('div', { class: 'pcal-fc' });
		this.desktopEl.appendChild(toolbar);
		this.desktopEl.appendChild(calEl);

		var today = startOfDay(new Date());

		this.fc = new FullCalendar.Calendar(calEl, {
			locale: 'fr',
			initialView: views[this.cfg.view] || 'dayGridMonth',
			headerToolbar: false,
			firstDay: this.cfg.firstDay,
			weekends: this.cfg.weekends,
			height: 'auto',
			fixedWeekCount: false,
			eventDisplay: 'block',
			displayEventEnd: true,
			nowIndicator: true,
			slotMinTime: this.cfg.slotMin,
			slotMaxTime: this.cfg.slotMax,
			allDaySlot: true,
			noEventsContent: t.noEventsMonth,
			eventTimeFormat: { hour: '2-digit', minute: '2-digit', hour12: false },
			slotLabelFormat: { hour: '2-digit', minute: '2-digit', hour12: false },
			views: {
				dayGridMonth: { dayHeaderFormat: { weekday: 'narrow' }, dayMaxEvents: false },
				timeGridWeek: { dayHeaderFormat: { weekday: 'short', day: 'numeric' }, allDayText: '' }
			},
			events: function (info, success, failure) {
				self.setStatus(t.loading);
				self.fetch(info.start, info.end).then(function (list) {
					self.setStatus('');
					success(self.visible(list));
				}).catch(function () {
					self.setStatus(t.error);
					failure(new Error('pcal'));
				});
			},
			dayCellClassNames: function (arg) {
				return arg.date < today ? ['pcal-past'] : [];
			},
			eventContent: function (arg) {
				if (arg.view.type.indexOf('list') === 0) { return true; }
				var ev = arg.event;
				var nodes = [];
				if (!ev.allDay) {
					nodes.push(el('div', { class: 'pcal-ev-time', text: self.range(ev.start, ev.end) }));
				}
				nodes.push(el('div', { class: 'pcal-ev-title', text: ev.title }));
				return { domNodes: nodes };
			},
			eventDidMount: function (arg) {
				arg.el.setAttribute('title', arg.event.title);
				if (arg.view.type.indexOf('list') !== 0) {
					arg.el.setAttribute('tabindex', '0');
					arg.el.setAttribute('role', 'button');
					arg.el.addEventListener('keydown', function (e) {
						if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); self.openModal(self.plain(arg.event)); }
					});
				}
			},
			eventClick: function (info) {
				info.jsEvent.preventDefault();
				self.openModal(self.plain(info.event));
			},
			datesSet: function (arg) {
				var isMonthly = arg.view.type !== 'timeGridWeek';
				var title = isMonthly ? cap(fmtMonthYear.format(arg.view.currentStart)) : cap(arg.view.title);
				self.titleBtn.innerHTML = '';
				self.titleBtn.appendChild(document.createTextNode(title + ' '));
				self.titleBtn.insertAdjacentHTML('beforeend', ICON_CHEV);
				self.todayBtn.textContent = isMonthly ? t.today : t.thisWeek;
				self.root.setAttribute('data-view', arg.view.type);
			}
		});
		this.fc.render();
	};

	Calendar.prototype.setStatus = function (msg) {
		if (this.statusEl) { this.statusEl.textContent = msg; }
	};

	/* ---------- Mobile ---------- */

	Calendar.prototype.renderMobile = function () {
		var self = this;
		var t = this.t;
		var first = new Date(this.mMonth.getFullYear(), this.mMonth.getMonth(), 1);
		var offset = (first.getDay() - this.cfg.firstDay + 7) % 7;
		var gridStart = addDays(first, -offset);
		var daysInMonth = new Date(first.getFullYear(), first.getMonth() + 1, 0).getDate();
		var weeks = Math.ceil((offset + daysInMonth) / 7);
		var gridEnd = addDays(gridStart, weeks * 7);
		var today = startOfDay(new Date());

		var box = this.mobileEl;
		box.innerHTML = '';
		box.classList.add('is-loading');

		// En-tête : date sélectionnée + bouton de vue.
		var dateBtn = el('button', { type: 'button', class: 'pcal-m-date', 'aria-haspopup': 'true', 'aria-expanded': 'false', title: t.pickMonth });
		dateBtn.appendChild(document.createTextNode(pad(this.mSelected.getDate()) + '/' + pad(this.mSelected.getMonth() + 1) + '/' + this.mSelected.getFullYear() + ' '));
		dateBtn.insertAdjacentHTML('beforeend', ICON_CHEV);
		dateBtn.addEventListener('click', function () {
			self.togglePopover(dateBtn, self.monthPicker(self.mMonth, function (y, m) { self.goMobileMonth(y, m); }));
		});
		var viewBtn = el('button', {
			type: 'button', class: 'pcal-icon-btn pcal-m-viewbtn' + (this.mShowMonth ? ' is-active' : ''),
			'aria-pressed': this.mShowMonth ? 'true' : 'false',
			'aria-label': t.list, title: t.list, html: ICON_CAL,
			onclick: function () { self.mShowMonth = !self.mShowMonth; self.renderMobile(); }
		});
		box.appendChild(el('div', { class: 'pcal-m-head' }, [el('div', { class: 'pcal-pop-anchor' }, [dateBtn]), viewBtn]));

		// Grille.
		var grid = el('div', { class: 'pcal-m-grid', role: 'grid' });
		for (var i = 0; i < 7; i++) {
			grid.appendChild(el('div', { class: 'pcal-m-wd', 'aria-hidden': 'true', text: fmtNarrow.format(addDays(gridStart, i)) }));
		}
		var cells = {};
		for (var d = 0; d < weeks * 7; d++) {
			(function (day) {
				var classes = ['pcal-m-day'];
				if (day.getMonth() !== first.getMonth()) { classes.push('is-other'); }
				if (day < today) { classes.push('is-past'); }
				if (sameDay(day, today)) { classes.push('is-today'); }
				if (sameDay(day, self.mSelected)) { classes.push('is-selected'); }
				var dots = el('span', { class: 'pcal-m-dots', 'aria-hidden': 'true' });
				var btn = el('button', {
					type: 'button', class: classes.join(' '),
					'aria-label': cap(fmtFullDay.format(day)),
					'aria-pressed': sameDay(day, self.mSelected) ? 'true' : 'false',
					onclick: function () {
						self.mSelected = day;
						if (day.getMonth() !== first.getMonth()) {
							self.mMonth = new Date(day.getFullYear(), day.getMonth(), 1);
						}
						self.mShowMonth = false;
						self.renderMobile();
					}
				}, [el('span', { class: 'pcal-m-num', text: String(day.getDate()) }), dots]);
				cells[ymd(day)] = dots;
				grid.appendChild(btn);
			})(addDays(gridStart, d));
		}
		box.appendChild(grid);

		var listEl = el('div', { class: 'pcal-m-list' });
		box.appendChild(listEl);

		// Navigation bas de page.
		var prevM = new Date(first.getFullYear(), first.getMonth() - 1, 1);
		var nextM = new Date(first.getFullYear(), first.getMonth() + 1, 1);
		var navPrev = el('button', { type: 'button', class: 'pcal-m-prev', onclick: function () { self.goMobileMonth(prevM.getFullYear(), prevM.getMonth()); } });
		navPrev.insertAdjacentHTML('beforeend', ICON_PREV);
		navPrev.appendChild(document.createTextNode(' ' + cap(fmtMonthShort.format(prevM)).replace('.', '')));
		var navNext = el('button', { type: 'button', class: 'pcal-m-next', onclick: function () { self.goMobileMonth(nextM.getFullYear(), nextM.getMonth()); } });
		navNext.appendChild(document.createTextNode(cap(fmtMonthShort.format(nextM)).replace('.', '') + ' '));
		navNext.insertAdjacentHTML('beforeend', ICON_NEXT);
		box.appendChild(el('div', { class: 'pcal-m-nav' }, [
			navPrev,
			el('button', { type: 'button', class: 'pcal-m-today', text: t.today, onclick: function () { var n = new Date(); self.mSelected = startOfDay(n); self.goMobileMonth(n.getFullYear(), n.getMonth(), true); } }),
			navNext
		]));

		var token = (this.mToken = (this.mToken || 0) + 1);
		this.setStatus(t.loading);
		this.fetch(gridStart, gridEnd).then(function (raw) {
			if (token !== self.mToken) { return; }
			self.setStatus('');
			box.classList.remove('is-loading');
			var events = self.visible(raw).map(function (e) { return self.plain(e); });
			events.sort(function (a, b) { return a.start - b.start; });

			// Points par jour.
			events.forEach(function (ev) {
				var endDay = ev.allDay ? addDays(ev.end, -1) : ev.end;
				if (!ev.allDay && ev.end > ev.start && ev.end.getHours() === 0 && ev.end.getMinutes() === 0) { endDay = addDays(ev.end, -1); }
				var lastDay = startOfDay(endDay);
				if (lastDay < startOfDay(ev.start)) { lastDay = startOfDay(ev.start); }
				for (var day = startOfDay(ev.start); day <= lastDay; day = addDays(day, 1)) {
					var dots = cells[ymd(day)];
					if (dots && dots.children.length < 3) {
						var color = self.cfg.mobileDots === 'category' ? ev.color : (day < today ? '' : 'var(--pcal-accent)');
						dots.appendChild(el('i', { style: color ? 'background:' + color : null }));
					}
				}
			});

			self.renderMobileList(listEl, events, first);
		}).catch(function () {
			if (token !== self.mToken) { return; }
			box.classList.remove('is-loading');
			self.setStatus(t.error);
		});
	};

	Calendar.prototype.goMobileMonth = function (y, m, keepSelected) {
		this.mMonth = new Date(y, m, 1);
		if (!keepSelected) {
			var now = new Date();
			this.mSelected = (now.getFullYear() === y && now.getMonth() === m) ? startOfDay(now) : new Date(y, m, 1);
		}
		this.renderMobile();
	};

	Calendar.prototype.renderMobileList = function (listEl, events, first) {
		var self = this;
		var t = this.t;
		var groups = [];

		var overlaps = function (ev, day) {
			var next = addDays(day, 1);
			return ev.start < next && (ev.end > day || (ev.end.getTime() === ev.start.getTime() && sameDay(ev.start, day)));
		};

		if (this.mShowMonth) {
			var last = new Date(first.getFullYear(), first.getMonth() + 1, 0);
			for (var d = new Date(first); d <= last; d = addDays(d, 1)) {
				var dayEvents = events.filter(function (ev) { return overlaps(ev, d); });
				if (dayEvents.length) { groups.push([new Date(d), dayEvents]); }
			}
			if (!groups.length) {
				listEl.appendChild(el('p', { class: 'pcal-m-empty', text: t.noEventsMonth }));
				return;
			}
		} else {
			groups.push([this.mSelected, events.filter(function (ev) { return overlaps(ev, self.mSelected); })]);
		}

		groups.forEach(function (g) {
			var day = g[0];
			var label = day.getDate() + ' ' + cap(fmtMonthLong.format(day));
			listEl.appendChild(el('div', { class: 'pcal-m-list-head' }, [el('span', { text: label })]));
			if (!g[1].length) {
				listEl.appendChild(el('p', { class: 'pcal-m-empty', text: t.noEvents }));
				return;
			}
			g[1].forEach(function (ev) {
				var when = ev.allDay ? label + ' · ' + t.allDay : label + ' ' + t.from + ' ' + self.range(ev.start, ev.end);
				listEl.appendChild(el('button', {
					type: 'button', class: 'pcal-m-item', style: '--pcal-event:' + ev.color,
					onclick: function () { self.openModal(ev); }
				}, [
					el('span', { class: 'pcal-m-item-when', text: when }),
					el('span', { class: 'pcal-m-item-title', text: ev.title })
				]));
			});
		});
	};

	/* ---------- Popup ---------- */

	Calendar.prototype.openModal = function (ev) {
		var self = this;
		var t = this.t;
		this.closeModal();
		this.lastFocus = document.activeElement;

		var p = ev.props || {};
		var card = el('div', { class: 'pcal-modal-card', tabindex: '-1', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'pcal-modal-title' });
		card.appendChild(el('button', { type: 'button', class: 'pcal-modal-close', 'aria-label': t.close, html: '&times;', onclick: function () { self.closeModal(); } }));
		card.appendChild(el('div', { class: 'pcal-modal-bar', style: 'background:' + ev.color }));
		card.appendChild(el('h3', { id: 'pcal-modal-title', class: 'pcal-modal-title', text: ev.title }));
		card.appendChild(el('p', { class: 'pcal-modal-when', text: this.when(ev) }));
		if (p.location) {
			card.appendChild(el('p', { class: 'pcal-modal-where' }, [el('strong', { text: t.location + ' : ' }), p.location]));
		}
		if (p.categories && p.categories.length) {
			var chips = el('div', { class: 'pcal-modal-cats' });
			p.categories.forEach(function (c) {
				chips.appendChild(el('span', { class: 'pcal-badge', style: 'background:' + c.color + ';color:' + c.textColor, text: c.name }));
			});
			card.appendChild(chips);
		}
		if (p.description) {
			card.appendChild(el('div', { class: 'pcal-modal-desc', html: p.description })); // HTML filtré par wp_kses_post côté serveur.
		}
		var actions = el('div', { class: 'pcal-modal-actions' });
		if (p.url) {
			actions.appendChild(el('a', { class: 'pcal-btn', href: p.url, target: '_blank', rel: 'noopener', text: t.moreInfo }));
		}
		if (p.permalink) {
			actions.appendChild(el('a', { class: 'pcal-btn', href: p.permalink, text: t.details }));
		}
		if (this.cfg.icsButton) {
			actions.appendChild(el('button', { type: 'button', class: 'pcal-btn pcal-btn-ghost', text: t.addToCal, onclick: function () { self.downloadIcs(ev); } }));
		}
		if (actions.children.length) { card.appendChild(actions); }

		var modal = el('div', { class: 'pcal-modal' }, [
			el('div', { class: 'pcal-modal-backdrop', onclick: function () { self.closeModal(); } }),
			card
		]);
		modal.style.setProperty('--pcal-accent', getComputedStyle(this.root).getPropertyValue('--pcal-accent'));
		document.body.appendChild(modal);
		document.body.classList.add('pcal-modal-open');
		this.modal = modal;
		card.focus();
		card.addEventListener('keydown', function (e) {
			if (e.key !== 'Tab') { return; }
			var f = card.querySelectorAll('a[href],button');
			if (!f.length) { return; }
			var firstF = f[0], lastF = f[f.length - 1];
			if (e.shiftKey && document.activeElement === firstF) { e.preventDefault(); lastF.focus(); }
			else if (!e.shiftKey && document.activeElement === lastF) { e.preventDefault(); firstF.focus(); }
		});
	};

	Calendar.prototype.closeModal = function () {
		if (!this.modal) { return; }
		this.modal.remove();
		this.modal = null;
		document.body.classList.remove('pcal-modal-open');
		if (this.lastFocus && this.lastFocus.focus) { this.lastFocus.focus(); }
	};

	/* ---------- Ajouter à mon agenda (.ics) ---------- */

	Calendar.prototype.downloadIcs = function (ev) {
		var esc = function (s) { return String(s || '').replace(/\\/g, '\\\\').replace(/;/g, '\\;').replace(/,/g, '\\,').replace(/\r?\n/g, '\\n'); };
		var dt = function (d) { return d.getFullYear() + pad(d.getMonth() + 1) + pad(d.getDate()) + 'T' + pad(d.getHours()) + pad(d.getMinutes()) + '00'; };
		var dd = function (d) { return d.getFullYear() + pad(d.getMonth() + 1) + pad(d.getDate()); };
		var now = new Date();
		var stamp = now.getUTCFullYear() + pad(now.getUTCMonth() + 1) + pad(now.getUTCDate()) + 'T' + pad(now.getUTCHours()) + pad(now.getUTCMinutes()) + '00Z';
		var tmp = document.createElement('div');
		tmp.innerHTML = (ev.props && ev.props.description) || '';
		var desc = (tmp.textContent || '').trim();
		var tz = this.cfg.timezone && this.cfg.timezone.indexOf('/') > 0 ? ';TZID=' + this.cfg.timezone : '';

		var lines = [
			'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//' + esc(this.cfg.siteName) + '//Calendrier Maison//FR', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
			'BEGIN:VEVENT',
			'UID:' + esc((ev.props && ev.props.uid) || ('pcal-' + ev.start.getTime() + '@' + location.hostname)),
			'DTSTAMP:' + stamp,
			ev.allDay ? 'DTSTART;VALUE=DATE:' + dd(ev.start) : 'DTSTART' + tz + ':' + dt(ev.start),
			ev.allDay ? 'DTEND;VALUE=DATE:' + dd(ev.end > ev.start ? ev.end : addDays(ev.start, 1)) : 'DTEND' + tz + ':' + dt(ev.end || ev.start),
			'SUMMARY:' + esc(ev.title)
		];
		if (ev.props && ev.props.location) { lines.push('LOCATION:' + esc(ev.props.location)); }
		if (desc) { lines.push('DESCRIPTION:' + esc(desc)); }
		if (ev.props && (ev.props.url || ev.props.permalink)) { lines.push('URL:' + (ev.props.url || ev.props.permalink)); }
		lines.push('END:VEVENT', 'END:VCALENDAR');

		var blob = new Blob([lines.join('\r\n') + '\r\n'], { type: 'text/calendar;charset=utf-8' });
		var a = document.createElement('a');
		a.href = URL.createObjectURL(blob);
		a.download = (ev.title || 'evenement').normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9]+/gi, '-').replace(/^-|-$/g, '').toLowerCase() + '.ics';
		document.body.appendChild(a);
		a.click();
		setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
	};

	/* ---------- Démarrage ---------- */

	function boot(scope) {
		(scope || document).querySelectorAll('.pcal-calendar[data-pcal]:not(.pcal-ready)').forEach(function (node) {
			if (typeof FullCalendar === 'undefined') { return; }
			node.pcal = new Calendar(node);
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function () { boot(); });
	} else {
		boot();
	}

	// Aperçu dans l'éditeur Elementor et contenus chargés dynamiquement (popups, onglets).
	var onElementor = function () {
		if (window.elementorFrontend && window.elementorFrontend.hooks) {
			window.elementorFrontend.hooks.addAction('frontend/element_ready/shortcode.default', function ($scope) {
				boot($scope && $scope[0] ? $scope[0] : document);
			});
		}
	};
	if (window.jQuery) {
		window.jQuery(window).on('elementor/frontend/init', onElementor);
	}
	window.pcalBoot = boot;
})();
