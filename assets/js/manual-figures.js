    (function wrapFigures() {
        var content = document.querySelector('.lisun-manual-content');
        if (!content) return;

        // Leave captioned illustrations and ordinary standalone photos alone.
        var iconSelector = 'img:not(.lisun-inline-icon)';
        function markIcon(img, width, height) {
            var frame = img.closest('figure, .wp-block-image, .wp-caption');
            if (frame && frame.querySelectorAll('img').length === 1) {
                frame.classList.add('lisun-icon-frame');
                var outer = frame.parentElement.closest('.wp-caption, .wp-block-image');
                if (outer && outer.querySelectorAll('img').length === 1) outer.classList.add('lisun-icon-frame');
            }
            img.classList.add('lisun-inline-icon');
            img.setAttribute('loading','eager');
            if (width && height) {
                var ratio = Math.min(1,160 / width,52 / height);
                img.style.setProperty('width',Math.max(1,Math.round(width * ratio))+'px','important');
            }
        }
        content.querySelectorAll('img').forEach(function(img) {
            var mode = img.getAttribute('data-lisun-mode');
            if (mode === 'large') return;
            var frame = img.closest('figure, .wp-block-image, .wp-caption');
            var para = img.closest('p,li,td,th');
            var text = para ? para.textContent.trim() : '';
            var next = (frame || para || img).nextElementSibling;
            var caption = /^(?:图(?:片)?|Figures?|Figs?\.?|Hình|図|Abb\.?)\s*\d/i;
            var size = (img.getAttribute('data-lisun-icon-size') || '').match(/^(\d+)x(\d+)$/);
            if (mode === 'inline') {
                markIcon(img,size && +size[1],size && +size[2]);
                return;
            }
            if (img.hasAttribute('data-lisun-word-large') || caption.test(text) || (frame && frame.querySelector('figcaption, .wp-caption-text')) ||
                (next && (next.matches('.manual-caption, .wp-caption-text') ||
                (next.tagName === 'P' && caption.test(next.textContent.trim()))))) return;
            if (size) { markIcon(img,+size[1],+size[2]); return; }
            if (!text || frame || img.closest('table')) return;
            function small(w,h) { return w > 0 && h > 0 && w <= 160 && h <= 52; }
            var w = Number(img.getAttribute('width')), h = Number(img.getAttribute('height'));
            if (/^\d+px$/.test(img.style.width)) w = parseInt(img.style.width,10);
            if (/^\d+px$/.test(img.style.height)) h = parseInt(img.style.height,10);
            if (small(w,h)) { markIcon(img,w,h); return; }
            if (w > 160 || h > 52) return;
            function check() {
                if (!small(img.naturalWidth,img.naturalHeight)) return;
                var box = img.closest('figure');
                if (box && box.querySelector('figcaption')) return;
                if (box && box.classList.contains('lisun-manual-figure') && box.childNodes.length === 1)
                    box.replaceWith(img);
                markIcon(img,img.naturalWidth,img.naturalHeight);
            }
            if (img.complete) check();
            else img.addEventListener('load', check, {once:true});
        });


        function wrapFigure(imgEl, captionEl) {
            var fig = document.createElement('figure');
            fig.className = 'lisun-manual-figure';
            if (captionEl && captionEl.contains(imgEl)) {
                // 图文同段（旧格式如 <p><img …>图3-4</p>）：<figure> 必须放到 <p> 外，
                // 否则下面 captionEl.remove() 会把刚包好的图一起从文档里删掉。
                captionEl.parentNode.insertBefore(fig, captionEl);
            } else {
                imgEl.parentNode.insertBefore(fig, imgEl);
            }
            if (captionEl && captionEl.contains(imgEl) && captionEl.querySelectorAll('img').length > 1) {
                // Move the whole group in document order before removing its caption paragraph.
                captionEl.querySelectorAll('img').forEach(function (image) {
                    if (!captionEl.contains(image)) return;
                    var media = image.closest('a, picture');
                    if (media && media.closest('a')) media = media.closest('a');
                    fig.appendChild(media && captionEl.contains(media) && !media.textContent.trim() ? media : image);
                    usedImgs.add(image);
                });
            } else {
                fig.appendChild(imgEl);
            }
            if (captionEl) {
                var cap = document.createElement('figcaption');
                cap.textContent = captionEl.textContent.trim();
                fig.appendChild(cap);
                captionEl.remove();
            }
        }

        // WordPress 图片块可能已经生成 .wp-caption 外层；若其中已有 figure，
        // 合并为单层 figure，避免 .wp-caption 和 .lisun-manual-figure 叠加出双边框。
        content.querySelectorAll('.wp-caption').forEach(function (wrapper) {
            var fig = wrapper.querySelector('figure');
            if (!fig) return;
            var oldCaption = wrapper.querySelector('figcaption, .wp-caption-text, p');
            if (!fig.querySelector('figcaption') && oldCaption && oldCaption !== fig) {
                var cap = document.createElement('figcaption');
                cap.textContent = oldCaption.textContent.trim();
                fig.appendChild(cap);
            }
            fig.classList.add('lisun-manual-figure');
            wrapper.parentNode.insertBefore(fig, wrapper);
            wrapper.remove();
        });

        // 有图注的：找 "图X" 段落 → 关联前后图片
        var usedFigs = new Set(), usedImgs = new Set();
        content.querySelectorAll('p').forEach(function (p) {
            var txt = p.textContent.trim();
            var isCaption = /^(?:图(?:片)?|Figures?|Figs?\.?|Hình|図|Abb\.?)\s*\d/i.test(txt);
            if (!isCaption || txt.length > 30) return;

            // 图片和图注在同一个 <p> 内：直接把它当图文段处理。
            // 原逻辑只在前后兄弟节点里找 <img>，找不到就会把“下一张图”当成自己的图，
            // 并在 captionEl.remove() 时删掉本段自己的图片（连续多图时连环丢图）。
            if (p.querySelector('img.lisun-inline-icon')) return;
            var ownImg = p.querySelector(iconSelector);
            if (ownImg) {
                if (usedImgs.has(ownImg)) return;
                usedImgs.add(ownImg);
                wrapFigure(ownImg, p);
                return;
            }

            var imgContainer = null;
            var node = p.previousElementSibling;
            for (var k = 0; k < 3 && node; k++) {
                if (node.tagName === 'FIGURE' && !node.classList.contains('lisun-icon-frame')) { imgContainer = node; break; }
                if (node.querySelector && node.querySelector(iconSelector)) { imgContainer = node; break; }
                node = node.previousElementSibling;
            }
            if (!imgContainer) {
                node = p.nextElementSibling;
                for (var kk = 0; kk < 3 && node; kk++) {
                    if (node.tagName === 'FIGURE' && !node.classList.contains('lisun-icon-frame')) { imgContainer = node; break; }
                    if (node.querySelector && node.querySelector(iconSelector)) { imgContainer = node; break; }
                    node = node.nextElementSibling;
                }
            }
            if (!imgContainer || usedFigs.has(imgContainer)) return;
            usedFigs.add(imgContainer);
            if (imgContainer.tagName === 'FIGURE') {
                imgContainer.classList.add('lisun-manual-figure');
                if (!imgContainer.querySelector('figcaption')) {
                    var cap = document.createElement('figcaption');
                    cap.textContent = p.textContent.trim();
                    imgContainer.appendChild(cap);
                    p.remove();
                }
                return;
            }
            var rawImg = imgContainer.tagName === 'IMG' ? imgContainer : imgContainer.querySelector(iconSelector);
            if (!rawImg) return;
            usedImgs.add(rawImg);
            wrapFigure(rawImg, p);
        });

        // 无图注的：所有裸 <img> 包上外框
        content.querySelectorAll(iconSelector).forEach(function (img) {
            if (img.closest('figure')) return;
            if (img.closest('.table-wrapper')) return;
            wrapFigure(img, null);
        });
    })();
