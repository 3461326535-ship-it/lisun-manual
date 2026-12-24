    (function wrapFigures() {
        var content = document.querySelector('.lisun-manual-content');
        if (!content) return;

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
            fig.appendChild(imgEl);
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
            var isCaption = /^图\s*\d/.test(txt) || /^图片\s*\d/.test(txt) || /^(?:Figure|Figures|Fig\.?|Figs\.?)\s*\d/i.test(txt);
            if (!isCaption || txt.length > 30) return;

            // 图片和图注在同一个 <p> 内：直接把它当图文段处理。
            // 原逻辑只在前后兄弟节点里找 <img>，找不到就会把“下一张图”当成自己的图，
            // 并在 captionEl.remove() 时删掉本段自己的图片（连续多图时连环丢图）。
            var ownImg = p.querySelector('img');
            if (ownImg) {
                if (usedImgs.has(ownImg)) return;
                usedImgs.add(ownImg);
                wrapFigure(ownImg, p);
                return;
            }

            var imgContainer = null;
            var node = p.previousElementSibling;
            for (var k = 0; k < 3 && node; k++) {
                if (node.tagName === 'FIGURE') { imgContainer = node; break; }
                if (node.querySelector && node.querySelector('img')) { imgContainer = node; break; }
                node = node.previousElementSibling;
            }
            if (!imgContainer) {
                node = p.nextElementSibling;
                for (var kk = 0; kk < 3 && node; kk++) {
                    if (node.tagName === 'FIGURE') { imgContainer = node; break; }
                    if (node.querySelector && node.querySelector('img')) { imgContainer = node; break; }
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
            var rawImg = imgContainer.tagName === 'IMG' ? imgContainer : imgContainer.querySelector('img');
            if (!rawImg) return;
            usedImgs.add(rawImg);
            wrapFigure(rawImg, p);
        });

        // 无图注的：所有裸 <img> 包上外框
        content.querySelectorAll('img').forEach(function (img) {
            if (img.closest('figure')) return;
            if (img.closest('.table-wrapper')) return;
            wrapFigure(img, null);
        });
    })();

