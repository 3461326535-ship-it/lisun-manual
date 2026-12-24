            (function () {
                function boot() {
                    var boxes = document.querySelectorAll('.lisun-video-qr[data-qr]');
                    if (!boxes.length || typeof qrcode === 'undefined') return;
                    for (var i = 0; i < boxes.length; i++) {
                        var box = boxes[i];
                        if (box.getAttribute('data-qr-done')) continue;
                        box.setAttribute('data-qr-done', '1');
                        var holder = box.querySelector('.lisun-video-qr-code') || box;
                        try {
                            var qr = qrcode(0, 'M');
                            qr.addData(box.getAttribute('data-qr'));
                            qr.make();
                            holder.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 0 });
                            var svg = holder.querySelector('svg');
                            if (svg) {
                                var n = qr.getModuleCount();
                                svg.removeAttribute('width');
                                svg.removeAttribute('height');
                                /* 2026-11-09 修正：createSvgTag 的坐标单位是 cellSize（此处 4），
                                   viewBox 必须同量级，否则只显示左上角一块（二维码变成大黑块）。 */
                                var cell = 4;
                                svg.setAttribute('viewBox', '0 0 ' + (n * cell) + ' ' + (n * cell));
                                svg.setAttribute('shape-rendering', 'crispEdges');
                            }
                        } catch (e) { /* 单条失败不影响页面 */ }
                    }
                }
                if (document.readyState === 'loading') {
                    document.addEventListener('DOMContentLoaded', boot);
                    window.addEventListener('load', boot);
                } else {
                    boot();
                }
            })();
