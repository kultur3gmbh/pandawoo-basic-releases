/* Canonical rich text control. Editor-only tokens never enter stored markup. */
(function () {
	'use strict';
	if (window.PandaRichText) return;
	const node = (tag, text) => {
		const el = document.createElement(tag);
		if (text) el.textContent = text;
		return el;
	};
	const selector = '[data-panda-code]';
	const pattern = /\{\{[^{}\n]+\}\}|\{[a-zA-Z_][\w.:-]*\}|\[\/?[a-zA-Z_][\w:-]*(?:\s+(?:"[^"]*"|'[^']*'|[^\]"'])*)?\/?\]/g;
	function token(code) {
		const chip = node('span', code);
		chip.dataset.pandaCode = code;
		chip.contentEditable = 'false';
		chip.draggable = true;
		chip.style.cssText = 'display:inline-block;background:#eee;border:1px solid #bbb;border-radius:4px;padding:0 3px;max-width:100%;overflow-wrap:anywhere;cursor:grab';
		return chip;
	}
	function protect(root) {
		const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
		const nodes = [];
		while (walker.nextNode()) if (!walker.currentNode.parentElement.closest(selector)) nodes.push(walker.currentNode);
		for (const text of nodes) {
			let offset = 0;
			const fragment = document.createDocumentFragment();
			for (const match of text.data.matchAll(pattern)) {
				fragment.append(text.data.slice(offset, match.index), token(match[0]));
				offset = match.index + match[0].length;
			}
			if (offset) {
				fragment.append(text.data.slice(offset));
				text.replaceWith(fragment);
			}
		}
	}
	function serialize(area) {
		const copy = area.cloneNode(true);
		copy.querySelectorAll(selector).forEach(chip => chip.replaceWith(document.createTextNode(chip.dataset.pandaCode)));
		return copy.innerHTML;
	}
	function mount(host, initial, change, options = {}) {
		const wrap = node('div'), bar = node('div'), area = node('div');
		wrap.className = 'panda-rich';
		wrap.style.cssText = 'grid-column:1/-1;width:100%;max-width:none;min-width:0;box-sizing:border-box';
		bar.style.cssText = 'display:flex;flex-wrap:wrap;align-items:center;gap:4px;padding:4px 0';
		area.style.cssText = 'box-sizing:border-box;width:100%;min-height:76px;padding:9px;border:1px solid #999;background:white;overflow-wrap:anywhere;cursor:text';
		area.contentEditable = 'true';
		area.setAttribute('role','textbox');
		area.setAttribute('aria-label',options.label || 'Text');
		wrap.append(bar,area);
		host.append(wrap);
		let saved, value, moving;
		function set(html) {
			if (value === html) return;
			value = html || '';
			const template = node('template');
			template.innerHTML = value;
			template.content.querySelectorAll('script,style,iframe,object,embed,svg,math,base,link,meta').forEach(el => el.remove());
			template.content.querySelectorAll('*').forEach(el => {
				for (const {name, value} of Array.from(el.attributes)) {
					if (/^(on|srcdoc|data-panda-code)/i.test(name) || /^(href|src|action|formaction)$/i.test(name) && /^javascript:/i.test(value.replace(/\s/g,''))) el.removeAttribute(name);
				}
			});
			area.replaceChildren(template.content);
			protect(area);
			saved = null;
		}
		function remember() {
			const sel = getSelection();
			if (sel.rangeCount && area.contains(sel.getRangeAt(0).commonAncestorContainer)) saved = sel.getRangeAt(0).cloneRange();
		}
		function select(range) {
			area.focus();
			const sel = getSelection();
			sel.removeAllRanges();
			sel.addRange(range);
			remember();
		}
		function restore() {
			if (!saved || !area.contains(saved.commonAncestorContainer)) {
				saved = document.createRange();
				saved.selectNodeContents(area);
				saved.collapse(false);
			}
			select(saved);
			return saved.cloneRange();
		}
		function sync() {
			remember();
			value = serialize(area);
			change(value);
		}
		function insert(code) {
			const range = restore(), chip = token(code);
			range.deleteContents();
			range.insertNode(chip);
			range.setStartAfter(chip);
			range.collapse(true);
			select(range);
			sync();
		}
		['keyup','mouseup','focusout','input'].forEach(event => area.addEventListener(event, remember));
		area.addEventListener('input', event => {
			if (!event.isComposing && /[}\]]$/.test(event.data || '') && saved?.collapsed && saved.startContainer.nodeType === 3) {
				const text = saved.startContainer;
				const prefix = text.data.slice(0, saved.startOffset);
				const match = Array.from(prefix.matchAll(pattern)).pop();
				if (match && match.index + match[0].length === prefix.length && prefix[match.index-1] !== '{') {
					saved.setStart(text, match.index);
					insert(match[0]);
					return;
				}
			}
			sync();
		});
		area.addEventListener('beforeinput', event => {
			if (options.inline && ['insertParagraph','insertLineBreak'].includes(event.inputType)) event.preventDefault();
		});
		area.addEventListener('keydown', event => {
			if (!['Backspace','Delete'].includes(event.key)) return;
			remember();
			if (!saved || !saved.collapsed) return;
			const backwards = event.key === 'Backspace';
			const at = saved.startContainer, offset = saved.startOffset;
			let adjacent;
			if (at.nodeType === 3) {
				if (offset !== (backwards ? 0 : at.length)) return;
				adjacent = backwards ? at.previousSibling : at.nextSibling;
			} else adjacent = at.childNodes[offset-(backwards ? 1 : 0)];
			if (adjacent?.matches?.(selector)) {
				event.preventDefault();
				adjacent.remove();
				sync();
			}
		});
		area.addEventListener('click', event => {
			const chip = event.target.closest(selector);
			if (!chip) return;
			const range = document.createRange();
			range.selectNode(chip);
			select(range);
		});
		area.addEventListener('paste', event => {
			event.preventDefault();
			const text = event.clipboardData.getData('text/plain');
			const tmp = node('div',text);
			protect(tmp);
			document.execCommand('insertHTML', false, tmp.innerHTML.replace(/\r?\n/g,'<br>'));
			sync();
		});
		area.addEventListener('dragstart', event => {
			moving = event.target.closest(selector);
			if (moving) event.dataTransfer.setData('application/x-panda-token',moving.dataset.pandaCode);
		});
		area.addEventListener('dragend', () => { moving = null; });
		function point(event) {
			event.preventDefault();
			event.stopPropagation();
			const {clientX:x,clientY:y} = event;
			let range = document.caretRangeFromPoint?.(x,y);
			const pos = !range && document.caretPositionFromPoint?.(x,y);
			if (pos) { range = document.createRange(); range.setStart(pos.offsetNode,pos.offset); }
			if (!range || !area.contains(range.startContainer)) return;
			const chip = event.target.closest(selector);
			if (chip) {
				const rect = chip.getBoundingClientRect();
				if (x < rect.left + rect.width/2) range.setStartBefore(chip);
				else range.setStartAfter(chip);
			}
			range.collapse(true);
			select(range);
		}
		const marker = node('span');
		marker.style.cssText = 'position:fixed;pointer-events:none;width:2px;background:#555;z-index:1000000';
		area.addEventListener('dragover', event => {
			point(event);
			if (!saved) return;
			const rect = saved.getBoundingClientRect();
			const box = area.getBoundingClientRect();
			marker.style.left = (rect.left || box.left+9)+'px';
			marker.style.top = (rect.top || box.top+9)+'px';
			marker.style.height = (rect.height || 18)+'px';
			document.body.append(marker);
		});
		['dragleave','drop','dragend'].forEach(name => area.addEventListener(name,()=>marker.remove()));
		area.addEventListener('drop', event => {
			point(event);
			const code = event.dataTransfer.getData('application/x-panda-token') || event.dataTransfer.getData('text/contactpanda-shortcode') || event.dataTransfer.getData('text/plain');
			if (!code) return;
			if (moving) {
				const range = restore();
				if (!moving.contains(range.startContainer)) range.insertNode(moving);
				moving = null;
				sync();
			} else if (code.match(pattern)?.[0] === code) insert(code);
			else document.execCommand('insertText',false,code);
		});
		function style(property, val) {
			const range = restore();
			if (range.collapsed) range.selectNodeContents(area);
			// Split only text boundaries. Keep paragraphs, links and token nodes intact.
			if (range.endContainer.nodeType === 3) range.endContainer.splitText(range.endOffset);
			if (range.startContainer.nodeType === 3 && range.startOffset) {
				const tail = range.startContainer.splitText(range.startOffset);
				range.setStart(tail,0);
			}
			const walker = document.createTreeWalker(area, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT);
			const parts = [];
			while (walker.nextNode()) {
				const item = walker.currentNode;
				if (!range.intersectsNode(item)) continue;
				if (item.nodeType === 3 ? item.length && !item.parentElement.closest(selector) : item.matches(selector)) parts.push(item);
			}
			const spans = parts.map(item => {
				const span = node('span');
				item.replaceWith(span);
				span.append(item);
				span.style[property] = val;
				return span;
			});
			if (spans.length) {
				range.setStartBefore(spans[0]);
				range.setEndAfter(spans[spans.length-1]);
				select(range);
				sync();
			}
		}
		function command(key, val) {
			restore();
			document.execCommand(key,false,val);
			sync();
		}
		function menu(label, values, apply) {
			const control = node('select');
			control.setAttribute('aria-label', label);
			control.style.cssText = 'width:auto;max-width:100%';
			control.add(new Option(label,''));
			values.forEach(v => control.add(new Option(v,v)));
			control.onchange = () => { if (control.value) apply(control.value); control.selectedIndex = 0; };
			bar.append(control);
		}
		menu('Schrift',['Arial','Verdana','Georgia','Times New Roman','Courier New','DejaVu Sans','DejaVu Serif'],v=>style('fontFamily',v));
		menu('Größe',[8,9,10,11,12,13,14,15,16,18,20,22,24,26,28,30,32,36,40,48,56,64,72].map(v=>v+(options.unit||'px')),v=>style('fontSize',v));
		for (const [label,prop] of [['Textfarbe','color'],['Hervorhebung','backgroundColor']]) {
			const holder = node('span'), color = node('input');
			color.type = 'color';
			color.title = label;
			color.setAttribute('aria-label',label);
			color.onchange = () => style(prop,color.value);
			holder.append(color);
			bar.append(holder);
			window.ContactPandaAdminUI?.enhanceColorPicker?.(color);
		}
		if (!options.inline) {
			menu('Absatz',['p','h1','h2','h3','h4'],v=>command('formatBlock',v));
			menu('Zeilenhöhe',['1','1.15','1.3','1.5','1.75','2'],v=>style('lineHeight',v));
			menu('Abstand',['0px','4px','8px','12px','16px','24px'],v=>{
				const range = restore();
				const paras = Array.from(area.querySelectorAll('p,li,div,h1,h2,h3,h4')).filter(p=>range.intersectsNode(p));
				if (!paras.length) { command('formatBlock','p'); paras.push(...area.querySelectorAll('p')); }
				paras.forEach(p=>p.style.marginBottom=v);
				sync();
			});
		}
		const actions = {bold:'Fett',italic:'Kursiv',underline:'Unterstreichen',strikeThrough:'Durchstreichen',createLink:'Link',unlink:'Link entfernen',removeFormat:'Format entfernen'};
		if (!options.inline) Object.assign(actions,{justifyLeft:'Links',justifyCenter:'Zentriert',justifyRight:'Rechts',justifyFull:'Blocksatz',insertUnorderedList:'Liste',insertOrderedList:'Nummerierung',indent:'Einrücken',outdent:'Ausrücken'});
		const icons = ['bold','italic','underline','strikethrough','admin-links','editor-unlink','removeformatting','alignleft','aligncenter','alignright','justify','ul','ol','indent','outdent'];
		Object.entries(actions).forEach(([key,label],i)=>{
			const button = node('button');
			button.type='button';
			button.title=label;
			button.setAttribute('aria-label',label);
			button.className='button button-small';
			button.dataset.pandaNoAutoIcon='1';
			const icon=node('span');
			icon.className='dashicons dashicons-'+(i===4||i===5?'':'editor-')+icons[i];
			button.append(icon);
			button.onmousedown=e=>e.preventDefault();
			button.onclick=()=>{
				const url=key==='createLink' ? prompt('URL') : undefined;
				if (key==='createLink' && !/^(https?:|mailto:|tel:|#|\/)/i.test(url||'')) return;
				command(key,url);
			};
			bar.append(button);
		});
		set(initial);
		return {area,wrap,set,insert};
	}
	// Retain the WordPress editor API for screens which load and save via TinyMCE.
	if (window.jQuery) jQuery(document).on('tinymce-editor-setup.pandaRich', function (_, editor) {
		if (!/^(?:panda_seasons_|pandawoo[_-]|contactpanda-)/.test(editor.id)) return;
		editor.settings.toolbar1 = 'formatselect fontselect fontsizeselect forecolor backcolor bold italic underline strikethrough alignleft aligncenter alignright alignjustify bullist numlist outdent indent link unlink removeformat undo redo';
		editor.settings.fontsize_formats = '8px 10px 12px 14px 16px 18px 20px 24px 28px 32px 36px 48px 64px';
		editor.on('SetContent init', () => {
			if (editor.getBody()) protect(editor.getBody());
		});
		editor.on('GetContent', event => {
			if (event.format === 'raw' || !event.content?.includes('data-panda-code')) return;
			const tmp = node('div');
			tmp.innerHTML = event.content;
			event.content = serialize(tmp);
		});
	});
	window.PandaRichText = {mount, serialize, protect};
})();
