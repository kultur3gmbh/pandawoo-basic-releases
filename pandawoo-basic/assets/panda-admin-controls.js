(function () {
	'use strict';
	var existing = window.ContactPandaAdminUI || {};
	var i18n = window.PANDAWOO_ADMIN_UI || {};
	var familyEnhanceColorPicker = typeof existing.enhanceColorPicker === 'function' ? existing.enhanceColorPicker.bind(existing) : null;
	var familyCreateImagePicker = typeof existing.createImagePicker === 'function' ? existing.createImagePicker.bind(existing) : null;

	function parseColor(value) {
		value = String(value || '').trim();
		var match;
		if ((match = value.match(/^#([0-9a-f]{3}|[0-9a-f]{6})$/i))) {
			var hex = match[1]; if (hex.length === 3) hex = hex.split('').map(function (part) { return part + part; }).join('');
			return {r:parseInt(hex.slice(0,2),16),g:parseInt(hex.slice(2,4),16),b:parseInt(hex.slice(4,6),16),a:1};
		}
		if ((match = value.match(/^rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})(?:\s*,\s*(0|1|0?\.\d+))?\s*\)$/i))) return {r:Math.min(255,+match[1]),g:Math.min(255,+match[2]),b:Math.min(255,+match[3]),a:match[4]===undefined?1:Math.min(1,Math.max(0,+match[4]))};
		return null;
	}
	function serialize(color) { function hex(part) { return Math.round(part).toString(16).padStart(2,'0'); } return color.a >= .999 ? '#'+hex(color.r)+hex(color.g)+hex(color.b) : 'rgba('+Math.round(color.r)+', '+Math.round(color.g)+', '+Math.round(color.b)+', '+Math.round(color.a*100)/100+')'; }
	function rgbToHsv(color) { var r=color.r/255,g=color.g/255,b=color.b/255,max=Math.max(r,g,b),min=Math.min(r,g,b),d=max-min,h=0;if(d){if(max===r)h=((g-b)/d)%6;else if(max===g)h=(b-r)/d+2;else h=(r-g)/d+4;h*=60;if(h<0)h+=360;}return {h:h,s:max?d/max:0,v:max,a:color.a}; }
	function hsvToRgb(color) { var c=color.v*color.s,part=color.h/60,x=c*(1-Math.abs(part%2-1)),rgb=[0,0,0];if(part<1)rgb=[c,x,0];else if(part<2)rgb=[x,c,0];else if(part<3)rgb=[0,c,x];else if(part<4)rgb=[0,x,c];else if(part<5)rgb=[x,0,c];else rgb=[c,0,x];var m=color.v-c;return {r:(rgb[0]+m)*255,g:(rgb[1]+m)*255,b:(rgb[2]+m)*255,a:color.a}; }

	function colors(field) {
		var globalPalette = Array.isArray(window.PandaWooAdminPalette) ? window.PandaWooAdminPalette.join(',') : '';
		var source = (field.dataset.colors || globalPalette || '#1d2327,#3858e9,#243342,#ffffff,#000000').split(','), unique = [];
		source.forEach(function (value) { var parsed = parseColor(value); value = parsed ? serialize(parsed) : ''; if (value && unique.indexOf(value) < 0) unique.push(value); });
		return unique;
	}

	function enhanceColorPicker(input) {
		if (!input || input.dataset.contactpandaColorReady === '1') return;
		if (familyEnhanceColorPicker) {
			familyEnhanceColorPicker(input);
			if (input.dataset.contactpandaColorReady === '1' || input.closest('.contactpanda-unified-color')) return;
		}
		input.dataset.contactpandaColorReady = '1';
		var field = input.closest('.contactpanda-settings-color-field,.contactpanda-color-field') || input.parentElement;
		field.classList.add('contactpanda-settings-color-field', 'contactpanda-color-field');
		var state = rgbToHsv(parseColor(input.dataset.contactpandaColorValue || input.value || input.getAttribute('value')) || {r:255,g:255,b:255,a:1});
		input.type = 'hidden';
		var picker = document.createElement('span'); picker.className = 'contactpanda-unified-color';
		var summary = document.createElement('span'); summary.className = 'contactpanda-unified-color-summary';
		var preview = document.createElement('button'); preview.type = 'button'; preview.className = 'contactpanda-unified-color-preview'; preview.innerHTML = '<span></span>';
		var text = document.createElement('input'); text.type = 'text'; text.className = 'contactpanda-unified-color-text';
		var theme = document.createElement('button'); theme.type = 'button'; theme.className = 'contactpanda-unified-color-theme'; theme.innerHTML = '<span class="dashicons dashicons-admin-site-alt3"></span>';
		var popover = document.createElement('span'); popover.className = 'contactpanda-unified-color-popover'; popover.hidden = true;
		var square = document.createElement('span'); square.className = 'contactpanda-unified-color-square'; square.innerHTML = '<span class="contactpanda-unified-color-square-handle"></span>';
		var hue = document.createElement('span'); hue.className = 'contactpanda-unified-color-slider is-hue'; hue.innerHTML = '<span></span>';
		var alpha = document.createElement('span'); alpha.className = 'contactpanda-unified-color-slider is-alpha'; alpha.innerHTML = '<span></span>'; popover.append(square,hue,alpha);
		var palette = document.createElement('span'); palette.className = 'contactpanda-unified-color-palette'; palette.hidden = true; var grid=document.createElement('span'); grid.className='contactpanda-unified-color-palette-grid'; palette.appendChild(grid);
		colors(field).forEach(function (color) { var swatch = document.createElement('button'); swatch.type = 'button'; swatch.className = 'contactpanda-unified-color-swatch'; swatch.style.backgroundColor = color; swatch.title = color; swatch.addEventListener('click', function () { update(color, true); palette.hidden = true; }); grid.appendChild(swatch); });
		function render(notify) { var rgb=hsvToRgb(state),value=serialize(rgb),solid='rgb('+Math.round(rgb.r)+','+Math.round(rgb.g)+','+Math.round(rgb.b)+')';input.value=value;text.value=value;preview.firstChild.style.backgroundColor=value;square.style.backgroundColor='hsl('+Math.round(state.h)+',100%,50%)';square.firstChild.style.left=(state.s*100)+'%';square.firstChild.style.top=((1-state.v)*100)+'%';hue.firstChild.style.top=((1-state.h/360)*100)+'%';alpha.style.setProperty('--contactpanda-alpha-color',solid);alpha.firstChild.style.top=((1-state.a)*100)+'%';if(notify){input.dispatchEvent(new Event('input',{bubbles:true}));input.dispatchEvent(new Event('change',{bubbles:true}));} }
		function update(next, notify) { next=parseColor(next);if(!next)return;state=rgbToHsv(next);render(notify); }
		function bind(control,callback){function move(event){var rect=control.getBoundingClientRect();callback(Math.min(1,Math.max(0,(event.clientX-rect.left)/rect.width)),Math.min(1,Math.max(0,(event.clientY-rect.top)/rect.height)));render(true);}control.addEventListener('pointerdown',function(event){event.preventDefault();control.setPointerCapture(event.pointerId);move(event);});control.addEventListener('pointermove',function(event){if(control.hasPointerCapture(event.pointerId))move(event);});}
		bind(square,function(x,y){state.s=x;state.v=1-y;});bind(hue,function(x,y){state.h=(1-y)*360;});bind(alpha,function(x,y){state.a=1-y;});
		input.contactPandaSetColor = function (next) { update(next, false); };
		preview.addEventListener('click', function () { popover.hidden=!popover.hidden;palette.hidden=true; });
		text.addEventListener('change', function () { update(text.value, true); });
		theme.addEventListener('click', function () { palette.hidden = !palette.hidden; popover.hidden=true; });
		summary.appendChild(preview); summary.appendChild(text); summary.appendChild(theme); picker.appendChild(summary); picker.appendChild(popover); picker.appendChild(palette); input.parentNode.insertBefore(picker, input); picker.insertBefore(input, summary); render(false);
	}

	function createImagePicker(options) {
		options = options || {};
		var root = document.createElement('div');
		root.className = 'contactpanda-image-picker';
		var drop = document.createElement('button');
		drop.type = 'button';
		drop.className = 'contactpanda-image-picker-drop';
		drop.innerHTML = '<span class="dashicons dashicons-format-image" aria-hidden="true"></span><span class="contactpanda-image-picker-drop-copy"><strong></strong><small></small></span><span class="contactpanda-image-picker-preview"></span><span class="contactpanda-image-picker-status" aria-live="polite"></span>';
		drop.querySelector('strong').textContent = options.dropLabel || i18n.dropImage || 'Click or drop an image here';
		drop.querySelector('.contactpanda-image-picker-drop-copy small').textContent = i18n.imageFormats || 'JPG, PNG, WebP or SVG';
		root.appendChild(drop);
		var emptyActions = document.createElement('span');
		emptyActions.className = 'contactpanda-image-picker-empty-actions';
		drop.appendChild(emptyActions);
		var selectedPanel = document.createElement('div');
		selectedPanel.className = 'contactpanda-image-picker-selected';
		selectedPanel.innerHTML = '<button type="button" class="contactpanda-image-picker-thumb" aria-label=""><img alt=""></button><span class="contactpanda-image-picker-details"><strong class="contactpanda-image-picker-name"></strong><small class="contactpanda-image-picker-meta"></small><span class="contactpanda-image-picker-actions"></span></span>';
		root.appendChild(selectedPanel);
		var actions = selectedPanel.querySelector('.contactpanda-image-picker-actions');
		var item = normalise(options.url ? {id:options.attachmentId, url:options.url, alt:options.alt, title:options.imageTitle, width:options.width, height:options.height} : null);

		function normalise(image) {
			if (!image || !(image.url || image.source_url)) return null;
			var url = image.url || image.source_url || '', file = (url.split('/').pop() || 'Image').split('?')[0];
			return {id:Number(image.id || image.attachment_id || 0), url:url, alt:image.alt || image.alt_text || '', title:image.title && image.title.rendered ? image.title.rendered : (image.title || image.name || file), width:Number(image.width || image.media_details && image.media_details.width || 0), height:Number(image.height || image.media_details && image.media_details.height || 0), mime:image.mime || image.mime_type || ''};
		}
		function meta() {
			var parts = [];
			if (item && item.width && item.height) parts.push(item.width + '×' + item.height + ' px');
			var format = item ? (item.mime.split('/')[1] || item.url.split('.').pop() || '').split('?')[0].toUpperCase() : '';
			if (format) parts.push(format === 'JPEG' ? 'JPG' : format);
			return parts.join(' · ') || i18n.image || 'Image';
		}
		function imageAction(action, icon, label, state) {
			var button = document.createElement('button');
			button.type = 'button';
			button.className = 'contactpanda-image-picker-action contactpanda-image-picker-' + action + (state ? ' is-' + state : '');
			button.title = label;
			button.setAttribute('aria-label', label);
			button.innerHTML = '<span class="dashicons dashicons-' + icon + '" aria-hidden="true"></span><span class="contactpanda-image-picker-action-label"></span>';
			button.querySelector('.contactpanda-image-picker-action-label').textContent = label;
			actions.appendChild(button);
			return button;
		}
		var replace = imageAction('replace', 'update', i18n.changeImage || 'Change image');
		var edit = imageAction('edit', 'edit', i18n.editImage || 'Edit image');
		var external = imageAction('external', 'admin-links', i18n.externalImage || 'Link external image');
		var remove = imageAction('remove', 'trash', options.removeLabel || i18n.removeImage || 'Remove image', 'danger');
		var emptyExternal = document.createElement('button');
		emptyExternal.type = 'button';
		emptyExternal.className = 'contactpanda-image-picker-action contactpanda-image-picker-external';
		emptyExternal.title = i18n.externalImage || 'Link external image';
		emptyExternal.setAttribute('aria-label', emptyExternal.title);
		emptyExternal.innerHTML = '<span class="dashicons dashicons-admin-links" aria-hidden="true"></span>';
		emptyActions.appendChild(emptyExternal);

		function render(notify) {
			var preview = root.querySelector('.contactpanda-image-picker-preview');
			preview.replaceChildren();
			root.classList.toggle('has-image', !!item);
			drop.hidden = !!item;
			selectedPanel.hidden = !item;
			if (item) {
				var thumbnail = selectedPanel.querySelector('img');
				thumbnail.src = item.url;
				thumbnail.alt = item.alt || '';
				selectedPanel.querySelector('.contactpanda-image-picker-thumb').setAttribute('aria-label', i18n.changeImage || 'Change image');
				selectedPanel.querySelector('.contactpanda-image-picker-name').textContent = item.title || i18n.selectedImage || 'Selected image';
				selectedPanel.querySelector('.contactpanda-image-picker-meta').textContent = meta();
				edit.hidden = !item.id;
			}
			if (notify && typeof options.onChange === 'function') options.onChange(item);
		}
		function select(image) { item = normalise(image); render(true); }
		function openMedia() {
			if (!window.wp || !wp.media) return;
			var frame = wp.media({title:options.title || i18n.chooseImage || 'Select image', button:{text:options.buttonLabel || i18n.useImage || 'Use image'}, multiple:false, library:{type:'image'}});
			frame.on('open', function () { if (item && item.id) frame.state().get('selection').add(wp.media.attachment(item.id)); });
			frame.on('select', function () { select(frame.state().get('selection').first().toJSON()); });
			frame.open();
		}
		function linkExternal(event) {
			if (event) { event.preventDefault(); event.stopPropagation(); }
			var url = window.prompt(i18n.externalImagePrompt || 'Enter the external image URL:', item ? item.url : '');
			if (url && /^https?:\/\//i.test(url.trim())) select({url:url.trim(), title:(url.split('/').pop() || 'External image').split('?')[0]});
		}
		function upload(files) {
			var file = Array.prototype.find.call(files || [], function (candidate) { return /^image\//.test(candidate.type); });
			if (!file || !window.wp || !wp.apiFetch) return;
			root.classList.add('is-uploading');
			root.querySelector('.contactpanda-image-picker-status').textContent = i18n.uploading || 'Uploading image…';
			var data = new FormData(); data.append('file', file, file.name);
			wp.apiFetch({path:'/wp/v2/media', method:'POST', body:data}).then(function (image) { select(image); root.querySelector('.contactpanda-image-picker-status').textContent = ''; }, function () { root.querySelector('.contactpanda-image-picker-status').textContent = i18n.uploadFailed || 'The image could not be uploaded.'; }).then(function () { root.classList.remove('is-uploading'); });
		}
		drop.addEventListener('click', openMedia);
		drop.addEventListener('dragover', function (event) { event.preventDefault(); root.classList.add('is-dragging'); });
		drop.addEventListener('dragleave', function () { root.classList.remove('is-dragging'); });
		drop.addEventListener('drop', function (event) { event.preventDefault(); root.classList.remove('is-dragging'); upload(event.dataTransfer.files); });
		selectedPanel.querySelector('.contactpanda-image-picker-thumb').addEventListener('click', openMedia);
		replace.addEventListener('click', openMedia);
		edit.addEventListener('click', openMedia);
		external.addEventListener('click', linkExternal);
		emptyExternal.addEventListener('click', linkExternal);
		remove.addEventListener('click', function () { select(null); });
		root.contactPandaSetImages = function (items) { item = normalise(items && items[0] ? items[0] : null); render(false); };
		render(false);
		return root;
	}

	existing.enhanceColorPicker = enhanceColorPicker;
	existing.createImagePicker = familyCreateImagePicker || createImagePicker;
	existing.enhance = function (root) { (root || document).querySelectorAll('.pandawoo-pro-admin input[type="color"]').forEach(enhanceColorPicker); };
	window.ContactPandaAdminUI = existing;
	document.addEventListener('DOMContentLoaded', function () { window.ContactPandaAdminUI.enhance(document); });
}());
