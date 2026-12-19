/* Canonical rich text control. Editor-only tokens never enter stored markup. */
(function () {
	'use strict';
	if (window.PandaRichText) return;
	const node = (tag, text) => {
		const el = document.createElement(tag);
		if (text) el.textContent = text;
		return el;
	};
	const css=node('style');
	css.textContent=`
	.panda-rich [hidden]{display:none!important}
	.panda-rich:fullscreen{background:white;padding:18px;overflow:auto}
	.panda-rich:fullscreen [role=textbox]{min-height:65vh!important}
	.panda-rich .panda-text-tools :is(select,button),.panda-rich details button{display:inline-flex!important;align-items:center;justify-content:center;flex:0 1 auto!important;min-width:0!important;width:auto!important;max-width:100%!important;height:32px!important;min-height:32px!important;padding:0 6px!important;margin:0!important;gap:4px!important;white-space:normal;line-height:1.2;font-size:12px!important;border-radius:4px;background:white;color:#34383c;border:1px solid #d6dade;cursor:pointer}
	.panda-rich .panda-text-tools select{padding-right:21px!important;max-width:120px!important}
	.panda-rich .panda-text-tools select[aria-label=Größe]{max-width:78px!important}
	.panda-rich .panda-text-tools button:is(:hover,[aria-pressed=true]){background:#5c5c5c!important;color:white!important}
	.panda-rich details{margin:8px 0}.panda-rich summary{cursor:pointer;font-weight:600}
	.panda-rich details :is(input,select){flex:1;min-width:100px!important;width:100px!important}
	.panda-rich [role=textbox] table td{border:1px solid #bbb}
	.panda-rich details button[hidden],.panda-rich .panda-text-tools [hidden]{display:none!important}
	.panda-rich [data-panda-code]{user-select:all}
	`;
	document.head.append(css);
	const selector = '[data-panda-code]';
	const pattern =
		/\{\{[^{}\n]+\}\}|\{(?:order_meta|item_meta|product_meta|variation_meta|user_meta):[^{}\r\n]{1,255}\}|\{[a-zA-Z_][\w.:-]*(?:\|[^{}\n]*)?\}|\[\/?[a-zA-Z_][\w:-]*(?:\s+(?:"[^"]*"|'[^']*'|[^\]"'])*)?\/?\]/g;
	function token(code) {
		const chip = node('span', code);
		chip.dataset.pandaCode = code;
		chip.contentEditable = 'false';
		chip.draggable = true;
		chip.style.cssText =
			'display:inline-block;background:#eee;border:1px solid #bbb;border-radius:4px;padding:0 3px;max-width:100%;overflow-wrap:anywhere;cursor:grab';
		return chip;
	}
	function protect(root) {
		const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
		const nodes = [];
		while (walker.nextNode())
			if (!walker.currentNode.parentElement.closest(selector)) nodes.push(walker.currentNode);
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
		copy
			.querySelectorAll(selector)
			.forEach((chip) => chip.replaceWith(document.createTextNode(chip.dataset.pandaCode)));
		return copy.innerHTML;
	}
	function mount(host, initial, change, options = {}) {
		const wrap = node('div'),
			bar = node('div'),
			area = node('div');
		wrap.className = 'panda-rich';
		wrap.style.cssText =
			'grid-column:1/-1;width:100%;max-width:none;min-width:0;box-sizing:border-box';
		bar.style.cssText = 'display:flex;flex-wrap:wrap;align-items:center;gap:4px;padding:4px 0';
		area.style.cssText =
			'box-sizing:border-box;width:100%;min-height:76px;padding:9px;border:1px solid #999;background:white;overflow-wrap:anywhere;cursor:text';
		area.contentEditable = 'true';
		area.setAttribute('role', 'textbox');
		area.setAttribute('aria-label', options.label || 'Text');
		wrap.append(bar, area);
		host.append(wrap);
		let saved, value, moving;
		function set(html) {
			if (value === html) return;
			value = html || '';
			const template = node('template');
			if(options.plain) template.content.append(document.createTextNode(value));
			else template.innerHTML = value;
			template.content
				.querySelectorAll('script,style,iframe,object,embed,svg,math,base,link,meta')
				.forEach((el) => el.remove());
			template.content.querySelectorAll('*').forEach((el) => {
				for (const { name, value } of Array.from(el.attributes)) {
					if (
						/^(on|srcdoc|data-panda-code)/i.test(name) ||
						(/^(href|src|action|formaction)$/i.test(name) &&
							/^javascript:/i.test(value.replace(/\s/g, '')))
					)
						el.removeAttribute(name);
				}
			});
			area.replaceChildren(template.content);
			protect(area);
			labelTokens();
			if(source.value!==value)source.value=value;
			saved = null;
		}
		function remember() {
			const sel = getSelection();
			if (sel.rangeCount && area.contains(sel.getRangeAt(0).commonAncestorContainer))
				saved = sel.getRangeAt(0).cloneRange();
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
		function readArea(){
			if(!options.plain)return serialize(area);
			const copy=area.cloneNode(true);
			copy.querySelectorAll(selector).forEach(chip=>chip.replaceWith(document.createTextNode(chip.dataset.pandaCode)));
			copy.querySelectorAll('br').forEach(br=>br.replaceWith('\n'));
			copy.querySelectorAll('div,p').forEach(block=>block.prepend('\n'));
			return copy.textContent;
		}
		function sync() {
			remember();
			labelTokens();value = readArea();
			change(value);
		}
		function insert(code) {
			if(!source.hidden){
				source.setRangeText(code,source.selectionStart,source.selectionEnd,'end');
				source.oninput();source.focus();return;
			}
			const range = restore(),
				chip = token(code);
			range.deleteContents();
			range.insertNode(chip);labelTokens();
			range.setStartAfter(chip);
			range.collapse(true);
			select(range);
			sync();
		}
		['keyup', 'mouseup', 'focusout', 'input'].forEach((event) =>
			area.addEventListener(event, remember),
		);
		area.addEventListener('input', (event) => {
			if (
				!event.isComposing &&
				/[}\]]$/.test(event.data || '') &&
				saved?.collapsed &&
				saved.startContainer.nodeType === 3
			) {
				const text = saved.startContainer;
				const prefix = text.data.slice(0, saved.startOffset);
				const match = Array.from(prefix.matchAll(pattern)).pop();
				if (
					match &&
					match.index + match[0].length === prefix.length &&
					prefix[match.index - 1] !== '{'
				) {
					saved.setStart(text, match.index);
					insert(match[0]);
					return;
				}
			}
			sync();
		});
		area.addEventListener('beforeinput', (event) => {
			if (options.inline && ['insertParagraph', 'insertLineBreak'].includes(event.inputType))
				event.preventDefault();
		});
		area.addEventListener('keydown', (event) => {
			if (!['Backspace', 'Delete'].includes(event.key)) return;
			remember();
			if (!saved || !saved.collapsed) return;
			const backwards = event.key === 'Backspace';
			const at = saved.startContainer,
				offset = saved.startOffset;
			let adjacent;
			if (at.nodeType === 3) {
				if (offset !== (backwards ? 0 : at.length)) return;
				adjacent = backwards ? at.previousSibling : at.nextSibling;
			} else adjacent = at.childNodes[offset - (backwards ? 1 : 0)];
			if (adjacent?.matches?.(selector)) {
				event.preventDefault();
				adjacent.remove();
				sync();
			}
		});
		area.addEventListener('click', (event) => {
			const chip = event.target.closest(selector);
			if (!chip) return;
			const range = document.createRange();
			range.selectNode(chip);
			select(range);
		});
		area.addEventListener('copy',event=>{
			const sel=getSelection();if(!sel.rangeCount)return;
			const tmp=node('div');tmp.append(sel.getRangeAt(0).cloneContents());
			if(!tmp.querySelector(selector))return;
			event.preventDefault();tmp.innerHTML=serialize(tmp);
			event.clipboardData.setData('text/plain',tmp.textContent);
			event.clipboardData.setData('text/html',tmp.innerHTML);
		});
		area.addEventListener('paste', (event) => {
			event.preventDefault();
			const text = event.clipboardData.getData('text/plain');
			const tmp = node('div', text);
			protect(tmp);
			document.execCommand('insertHTML', false, tmp.innerHTML.replace(/\r?\n/g, '<br>'));
			sync();
		});
		area.addEventListener('dragstart', (event) => {
			moving = event.target.closest(selector);
			if (moving) event.dataTransfer.setData('application/x-panda-token', moving.dataset.pandaCode);
		});
		area.addEventListener('dragend', () => {
			moving = null;
		});
		function point(event) {
			event.preventDefault();
			event.stopPropagation();
			const { clientX: x, clientY: y } = event;
			let range = document.caretRangeFromPoint?.(x, y);
			const pos = !range && document.caretPositionFromPoint?.(x, y);
			if (pos) {
				range = document.createRange();
				range.setStart(pos.offsetNode, pos.offset);
			}
			if (!range || !area.contains(range.startContainer)) return;
			const chip = event.target.closest(selector);
			if (chip) {
				const rect = chip.getBoundingClientRect();
				if (x < rect.left + rect.width / 2) range.setStartBefore(chip);
				else range.setStartAfter(chip);
			}
			range.collapse(true);
			select(range);
		}
		const marker = node('span');
		marker.style.cssText =
			'position:fixed;pointer-events:none;width:2px;background:#555;z-index:1000000';
		area.addEventListener('dragover', (event) => {
			point(event);
			if (!saved) return;
			const rect = saved.getBoundingClientRect();
			const box = area.getBoundingClientRect();
			marker.style.left = (rect.left || box.left + 9) + 'px';
			marker.style.top = (rect.top || box.top + 9) + 'px';
			marker.style.height = (rect.height || 18) + 'px';
			document.body.append(marker);
		});
		['dragleave', 'drop', 'dragend'].forEach((name) =>
			area.addEventListener(name, () => marker.remove()),
		);
		area.addEventListener('drop', (event) => {
			point(event);
			const code =
				event.dataTransfer.getData('application/x-panda-token') ||
				event.dataTransfer.getData('text/contactpanda-shortcode') ||
				event.dataTransfer.getData('text/plain');
			if (!code) return;
			if (moving) {
				const range = restore();
				if (!moving.contains(range.startContainer)) range.insertNode(moving);
				moving = null;
				sync();
			} else if (code.match(pattern)?.[0] === code) insert(code);
			else document.execCommand('insertText', false, code);
		});
		function style(property, val) {
			const range = restore();
			if (range.collapsed) range.selectNodeContents(area);
			// Split only text boundaries. Keep paragraphs, links and token nodes intact.
			if (range.endContainer.nodeType === 3) range.endContainer.splitText(range.endOffset);
			if (range.startContainer.nodeType === 3 && range.startOffset) {
				const tail = range.startContainer.splitText(range.startOffset);
				range.setStart(tail, 0);
			}
			const walker = document.createTreeWalker(
				area,
				NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT,
			);
			const parts = [];
			while (walker.nextNode()) {
				const item = walker.currentNode;
				if (!range.intersectsNode(item)) continue;
				if (
					item.nodeType === 3
						? item.length && !item.parentElement.closest(selector)
						: item.matches(selector)
				)
					parts.push(item);
			}
			const spans = parts.map((item) => {
				const span = node('span');
				item.replaceWith(span);
				span.append(item);
				span.style[property] = val;
				return span;
			});
			if (spans.length) {
				range.setStartBefore(spans[0]);
				range.setEndAfter(spans[spans.length - 1]);
				select(range);
				sync();
			}
		}
		// Retain structure and atomic placeholders, never pasted styling or hidden code.
		function cleanFragment(fragment) {
			const clean = document.createDocumentFragment();
			function walk(parent, input) {
				for (const child of input.childNodes) {
					if (child.nodeType === Node.TEXT_NODE) {
						parent.append(document.createTextNode(child.data));
						continue;
					}
					if (child.nodeType !== Node.ELEMENT_NODE) continue;
					if (child.matches(selector)) {
						parent.append(token(child.dataset.pandaCode));
						continue;
					}
					if (child.matches('script,style,meta,link,iframe,object,embed,template,[hidden]') ||
						child.style.display === 'none' || child.style.visibility === 'hidden') continue;
					const tag = child.localName;
					if (tag === 'br') parent.append(node('br'));
					else if (/^(p|div|h[1-6]|li|blockquote|section|tr|pre|address)$/.test(tag)) {
						const paragraph = node(/^(p|h[1-6]|pre|address)$/.test(tag) ? 'p' : 'div');
						walk(paragraph, child);
						if (!paragraph.childNodes.length) paragraph.append(node('br'));
						parent.append(paragraph);
					} else {
						if (/^t[hd]$/.test(tag) && child.previousElementSibling) parent.append(' ');
						walk(parent, child);
					}
				}
			}
			walk(clean, fragment);
			return clean;
		}
		function eraseFormatting() {
			if (!source.hidden) return;
			remember();
			const range = restore();
			if (range.collapsed) range.selectNodeContents(area);
			const whole = document.createRange();
			whole.selectNodeContents(area);
			const cleaned = cleanFragment(range.cloneContents());
			const output = node('div');
			// Split inline ancestors so an enclosing link or font cannot reapply its style.
			const before = whole.cloneRange(), after = whole.cloneRange();
			before.setEnd(range.startContainer, range.startOffset);
			after.setStart(range.endContainer, range.endOffset);
			const prefix = before.cloneContents(), suffix = after.cloneContents();
			const hasText = part => part.textContent.length || part.querySelector('br,img,hr');
			const start = range.startContainer.nodeType === 1 ? range.startContainer : range.startContainer.parentElement;
			const line = start.closest('p,div,li,blockquote,h1,h2,h3,h4,h5,h6,td,th');
			if (line && line !== area && area.contains(line) && line.contains(range.endContainer)) {
				const left = document.createRange(), right = document.createRange();
				left.selectNodeContents(line);
				right.selectNodeContents(line);
				left.setEnd(range.startContainer, range.startOffset);
				right.setStart(range.endContainer, range.endOffset);
				const a = left.cloneContents(), z = right.cloneContents();
				const copy = area.cloneNode(true);
				const index = Array.from(area.querySelectorAll('*')).indexOf(line);
				const target = copy.querySelectorAll('*')[index];
				target.replaceChildren();
				const appendSide = side => {
					for (const item of Array.from(side.querySelectorAll('b,i,strong,em,span,a,font,u')).reverse()) {
						if (!hasText(item)) item.remove();
					}
					if (!hasText(side)) return;
					const wrapper = node('span');
					wrapper.style.cssText = line.style.cssText;
					wrapper.className = line.className;
					if (line.style.cssText || line.className) {
						wrapper.append(side);
						target.append(wrapper);
					} else target.append(side);
				};
				appendSide(a);
				target.append(cleaned);
				appendSide(z);
				target.removeAttribute('style');
				target.removeAttribute('class');
				output.append(...copy.childNodes);
			} else {
				if (hasText(prefix)) output.append(prefix);
				output.append(cleaned);
				if (hasText(suffix)) output.append(suffix);
			}
			select(whole);
			document.execCommand('insertHTML', false, output.innerHTML || '<br>');
			sync();
		}
		function command(key, val) {
			if (key === 'removeFormat') return eraseFormatting();
			restore();
			document.execCommand(key, false, val);
			sync();
		}
		const extra=node('div'), modes=node('div'), source=node('textarea'), pool=node('details');
		source.hidden=extra.hidden=true;
		source.setAttribute('aria-label','HTML-Code');
		source.spellcheck=false;
		wrap.prepend(modes);
		bar.after(extra);
		wrap.append(source,pool);
		const labels=new Map();
		function labelTokens(){
			for(const chip of area.querySelectorAll(selector)){
				const code=chip.dataset.pandaCode;
				chip.title=code;
				chip.textContent=labels.get(code)||code;
			}
		}
		function button(target,title,fn,path){
			const b=node('button',path?'':title);
			b.type='button'; b.title=title; b.setAttribute('aria-label',title);
			b.dataset.pandaNoAutoIcon='1';
			b.className='button button-small';
			if(path)b.innerHTML='<svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.45" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="'+path+'"/></svg>';
			b.onmousedown=e=>e.preventDefault();
			b.onclick=fn;
			target.append(b);
			return b;
		}
		const more=button(modes,'Weitere Werkzeuge',()=>{
			extra.hidden=!extra.hidden;
			more.textContent=extra.hidden?'Weitere Werkzeuge':'Weniger Werkzeuge';
			more.setAttribute('aria-expanded',String(!extra.hidden));
			more.setAttribute('aria-label',more.textContent);
		});
		more.setAttribute('aria-expanded','false');
		function mode(code){
			area.hidden=bar.hidden=more.hidden=code;
			extra.hidden=code||more.getAttribute('aria-expanded')!=='true';
			source.hidden=!code;
			visual.setAttribute('aria-pressed',String(!code));
			html.setAttribute('aria-pressed',String(code));
			if(code){source.value=value;source.focus()}
			else area.focus();
		}
		const visual=button(modes,'Visuell',()=>mode(false)),html=button(modes,'HTML-Code',()=>mode(true));
		visual.setAttribute('aria-pressed','true');
		source.oninput=()=>{
			set(source.value);
			value=readArea();
			change(value);
		};
		function menu(target,label,values,apply){
			const control=node('select');
			control.setAttribute('aria-label',label);
			control.add(new Option(label,''));
			for(const v of values){
				if(!v){const sep=new Option('────────','');sep.disabled=true;control.add(sep)}
				else control.add(Array.isArray(v)?new Option(...v):new Option(v,v));
			}
			control.onchange=()=>{if(control.value)apply(control.value);control.selectedIndex=0};
			target.append(control);
		}
		const fonts=new Set(window.PandaEditorFonts||[]);
		const styles=getComputedStyle(document.documentElement);
		for(const prop of styles)if(/^--wp--preset--font-family--/.test(prop)){
			const name=styles.getPropertyValue(prop).split(',')[0].replace(/["']/g,'').trim();
			if(name)fonts.add(name);
		}
		if(!options.inline)menu(bar,'Absatz',[['Absatz','p'],['DIV-Container','div'],...[1,2,3,4,5,6].map(n=>['Überschrift '+n,'h'+n]),['Vorformatiert','pre']],v=>command('formatBlock',v));
		menu(bar,'Schrift',[...fonts,...(fonts.size?[null]:[]),...['Arial','Verdana','Georgia','Times New Roman','Courier New','DejaVu Sans','DejaVu Serif'].filter(f=>!fonts.has(f))],v=>style('fontFamily',v));
		menu(bar,'Größe',[8,9,10,11,12,13,14,15,16,18,20,22,24,26,28,30,32,36,40,44,48,56,64,72].map(v=>v+(options.unit||'px')),v=>style('fontSize',v));
		for(const [key,title,path] of [
			['bold','Fett','M7 4h6a4 4 0 0 1 0 8H7zm0 8h7a4 4 0 0 1 0 8H7z'],
			['italic','Kursiv','M10 4h9M5 20h9M15 4 9 20'],
			['underline','Unterstreichen','M6 4v7a6 6 0 0 0 12 0V4M4 21h16'],
			['strikeThrough','Durchstreichen','M17 6C14 2 6 3 7 8Q7 10 12 12T17 17C17 21 9 22 6 18M3 12h18']
		])button(bar,title,()=>command(key),path);
		const holder=node('span'), color=node('input');
		color.type='color';color.title='Textfarbe';color.setAttribute('aria-label','Textfarbe');
		color.onchange=()=>style('color',color.value);
		holder.append(color);bar.append(holder);window.ContactPandaAdminUI?.enhanceColorPicker?.(color);
		button(bar,'Formatierung und Codes bereinigen',eraseFormatting,'M4 16 14 4q1-1 2 0l5 4q1 1 0 2L11 21H8l-4-4q-1-1 0-2M9 10l8 7M10 21h11');
		button(bar,'Zeichenformatierung entfernen',()=>{restore();document.execCommand('removeFormat');sync()},'M5 4h15M13 4 8 20M4 20h7M15 15l6 6m0-6-6 6');
		const menus=node('div'),row=node('div');
		extra.append(menus,row);
		const tools={
			'Bearbeiten':[['Rückgängig','undo'],['Wiederholen','redo'],['Suchen und ersetzen',()=>{
				const term=prompt('Suchen');if(!term)return;
				const replacement=prompt('Ersetzen durch');if(replacement===null)return;
				const walker=document.createTreeWalker(area,NodeFilter.SHOW_TEXT);
				while(walker.nextNode()){const n=walker.currentNode;if(!n.parentElement.closest(selector))n.data=n.data.split(term).join(replacement)}
				protect(area);labelTokens();sync();
			}]],
			'Ansicht':[['Vollbild',()=>{if(document.fullscreenElement)document.exitFullscreen();else wrap.requestFullscreen?.()}]],
			'Einfügen':[['Link',()=>{const url=prompt('URL');if(/^(https?:|mailto:|tel:|#|\/)/i.test(url||''))command('createLink',url)}],['Link entfernen','unlink'],['Sonderzeichen',()=>{const ch=prompt('Sonderzeichen','€');if(ch)command('insertText',ch)}]],
			'Format':[['Fett','bold'],['Kursiv','italic'],['Unterstreichen','underline'],['Formatierung entfernen','removeFormat']]
		};
		if(!options.inline)tools.Tabelle=[['Tabelle einfügen',()=>{
			const rows=Math.min(30,Math.floor(+prompt('Zeilen','2'))),cols=Math.min(12,Math.floor(+prompt('Spalten','2')));
			if(rows>0&&cols>0)command('insertHTML','<table style="width:100%"><tbody>'+('<tr>'+'<td> </td>'.repeat(cols)+'</tr>').repeat(rows)+'</tbody></table><p><br></p>');
		}],['Tabelle entfernen',()=>{const n=restore().startContainer;(n.nodeType===3?n.parentElement:n).closest('table')?.remove();sync()}]];
		Object.entries(tools).forEach(([name,entries])=>menu(menus,name,entries.map(([title],i)=>[title,String(i)]),v=>{
			const action=entries[v][1];if(typeof action==='function')action();else command(action)
		}));
		const commands=[
			['undo','Rückgängig','M4 5v7h7M4 12Q18 0 21 17'],['redo','Wiederholen','M20 5v7h-7M20 12Q6 0 3 17'],
			['justifyLeft','Links','M4 5h16M4 10h10M4 15h16M4 20h10'],['justifyCenter','Zentriert','M4 5h16M7 10h10M4 15h16M7 20h10'],
			['justifyRight','Rechts','M4 5h16M10 10h10M4 15h16M10 20h10'],['justifyFull','Blocksatz','M4 5h16M4 10h16M4 15h16M4 20h16'],
			['insertUnorderedList','Liste','M3 6h1m5 0h12M3 12h1m5 0h12M3 18h1m5 0h12'],['insertOrderedList','Nummerierung','M3 4h1v5M2 14q4-3 3 1l-3 4h4M9 7h12M9 16h12'],
			['outdent','Ausrücken','M4 4h16M4 20h16M7 9l-3 3 3 3M11 9h9M11 15h9'],['indent','Einrücken','M4 4h16M4 20h16M4 9l3 3-3 3M11 9h9M11 15h9']
		];
		for(const [key,title,path] of commands.slice(0,options.inline?2:undefined))button(row,title,()=>command(key),path);
		if(!options.inline){
			menu(row,'Zeilenhöhe',['1','1.15','1.3','1.5','1.75','2'],v=>style('lineHeight',v));
			menu(row,'Abstand',['0px','4px','8px','12px','16px','24px'],v=>{
				const range=restore();
				if(!area.querySelector('p,li,div,h1,h2,h3,h4,h5,h6,pre'))command('formatBlock','p');
				for(const p of area.querySelectorAll('p,li,div,h1,h2,h3,h4,h5,h6,pre'))if(range.intersectsNode(p))p.style.marginBottom=v;
				sync();
			});
		}
		button(row,'Link',tools.Einfügen[0][1],'M10 14l4-4M7 10l-3 3a5 5 0 0 0 7 7l3-3M17 14l3-3a5 5 0 0 0-7-7l-3 3');
		button(row,'Link entfernen',()=>command('unlink'),'M4 4l16 16M5 12q-5 8 6 7M13 5q11-1 6 7');
		const toolbar='display:flex;align-items:center;gap:4px;flex-wrap:wrap;padding:4px 0;width:100%;box-sizing:border-box';
		for(const part of [bar,modes,menus,row]){part.style.cssText=toolbar;part.className='panda-text-tools'}
		more.style.marginRight='auto';
		source.style.cssText='width:100%;box-sizing:border-box;min-height:180px;font:14px/1.5 monospace';
		function catalog(items){
			const fields=options.wooFields && window.PandaWooFields;
			if(fields) items=items.concat(fields.items);
			pool.hidden=!items.length;
			pool.replaceChildren(node('summary','Shortcodes einfügen'));
			const filters=node('div'),search=node('input'),group=node('select'),list=node('div');
			group.setAttribute('aria-label','Kategorie');group.add(new Option('Alle Kategorien',''));
			search.type='search';search.placeholder='Shortcodes suchen';search.setAttribute('aria-label',search.placeholder);
			filters.style.cssText=list.style.cssText=toolbar;
			if(fields)list.style.cssText+=';max-height:240px;overflow:auto;align-content:flex-start';
			filters.append(group,search);pool.append(filters,list,node('small','Zum Einfügen anklicken oder an die Textposition ziehen.'));
			if(fields){
				const manual=node('div'),type=node('select'),key=node('input');
				manual.style.cssText=toolbar;
				type.setAttribute('aria-label','Quelle des Meta-Keys');
				for(const [id,title] of Object.entries(fields.sources))type.add(new Option(title,id));
				key.placeholder='Meta-Key';key.setAttribute('aria-label','Meta-Key');key.maxLength=255;
				manual.append(type,key);
				const add=()=>{
					const name=key.value.trim();
					const flat=name.toLowerCase().replace(/[^a-z0-9]/g,'');
					if(!/^[\p{L}\p{N}_.:\/ -]+$/u.test(name)||/password|passwd|passwort|secret|token|key|nonce|auth|credential|session|cookie|salt|hash|license|licence|lizenz|payment|stripe|paypal|card|credit|cvv|cvc|iban|bank|capabilities|transaction|private|security|webhook/.test(flat)||(/^(?:_|wp_)/.test(name)&&!(type.value==='order_meta'&&/^_wc_(?:billing|shipping|other)\//.test(name)))){
						key.setCustomValidity('Öffentlichen, nicht sensiblen Meta-Key angeben.');key.reportValidity();return;
					}
					const code='{'+type.value+':'+name+'}';
					labels.set(code,fields.sources[type.value]+' · '+name);insert(code);key.value='';
				};
				key.oninput=()=>key.setCustomValidity('');
				key.onkeydown=e=>{if(e.key==='Enter'){e.preventDefault();add()}};
				button(manual,'Meta-Key einfügen',add);pool.append(manual);
				pool.append(node('small','Nur für die Ausgabe freigegebene Daten verwenden. Mehrere Positionen werden mit Komma verbunden.'));
			}
			for(const item of items){
				if(!item.code)continue;
				const label=item.label||item.code, category=item.category||item.code.replace(/^[{[\s]+/,'').split(/[._:\s}\]]/)[0];
				labels.set(item.code,label);
				if(!Array.from(group.options).some(o=>o.value===category))group.add(new Option(category,category));
				const chip=button(list,label,()=>insert(item.code));
				if(fields)chip.style.cssText='max-width:100%;white-space:normal;overflow-wrap:anywhere;height:auto';
				chip.draggable=true;chip.title=item.code;chip.dataset.group=category;
				if(item.attr)chip.dataset[item.attr]=item.code;
				chip.ondragstart=e=>{e.dataTransfer.setData('application/x-panda-token',item.code);e.dataTransfer.setData('text/plain',item.code)};
			}
			group.onchange=search.oninput=()=>{for(const chip of list.children)chip.hidden=!!(group.value&&chip.dataset.group!==group.value)||!(chip.title+' '+chip.textContent).toLowerCase().includes(search.value.toLowerCase())};
			labelTokens();
		}
		if(options.plain){
			bar.remove();extra.remove();more.remove();area.style.whiteSpace='pre-wrap';
			html.textContent='Vorlagencode';html.setAttribute('aria-label','Vorlagencode');
			area.addEventListener('beforeinput',e=>{if(e.inputType.startsWith('format'))e.preventDefault()});
		}
		catalog(options.items||[]);
		set(initial);
		return {area,wrap,set,insert,catalog,read:()=>value,reset:()=>{pool.open=false;if(!extra.hidden)more.click();if(!source.hidden)mode(false)}};

	}
	// Retain the WordPress editor API for screens which load and save via TinyMCE.
	if (window.jQuery)
		jQuery(document).on('tinymce-editor-setup.pandaRich', function (_, editor) {
			if (!/^(?:panda_seasons_|pandawoo[_-]|contactpanda-)/.test(editor.id)) return;
			editor.settings.toolbar1 =
				'formatselect fontselect fontsizeselect forecolor bold italic underline strikethrough alignleft aligncenter alignright alignjustify bullist numlist outdent indent link unlink removeformat undo redo';
			editor.settings.fontsize_formats =
				'8px 10px 12px 14px 16px 18px 20px 24px 28px 32px 36px 48px 64px';
			let shared, updating=false;
			editor.on('init',()=>{
				const shell=editor.getContainer();
				const host=node('div');
				const wp=shell.closest('.wp-editor-wrap')||shell;
				wp.before(host);
				const initial=editor.getContent();
				shared=mount(host,initial,html=>{
					updating=true;
					try{editor.setContent(html);editor.save();editor.fire('change')}finally{updating=false}
				},{label:editor.id,items:Array.from(document.querySelectorAll('[data-pandawoo-tab-token]')).filter(()=>editor.id.startsWith('pandawoo-tab-editor-')).map(t=>({code:t.dataset.pandawooTabToken,label:t.textContent.trim()}))});
				editor.pandaRich=shared;
				wp.style.setProperty('display','none','important');
				editor.on('remove',()=>{host.remove();wp.style.removeProperty('display')});
				editor.on('change input SetContent',()=>{if(!updating)shared.set(editor.getContent())});
			});
			editor.on('SetContent init', () => {
				if (editor.getBody()) protect(editor.getBody());
			});
			editor.on('GetContent', (event) => {
				if (event.format === 'raw' || !event.content?.includes('data-panda-code')) return;
				const tmp = node('div');
				tmp.innerHTML = event.content;
				event.content = serialize(tmp);
			});
		});
	window.PandaRichText = { mount, serialize, protect };
	document.querySelectorAll('[data-pw-mapping]').forEach(row=>{
		const select=row.previousElementSibling.querySelector('select'),field=row.querySelector('textarea');
		const host=node('div');
		field.after(host);
		let control;
		function toggle(){
			const template=select.value==='template';
			row.hidden=!template && select.value!=='fixed';
			field.hidden=template;host.hidden=!template;
			if(template){
				if(!control)control=mount(host,field.value,v=>{field.value=v},{wooFields:true,plain:true,label:field.getAttribute('aria-label')});
				else control.set(field.value);
			}
		}
		select.addEventListener('change',toggle);toggle();
	});
})();
