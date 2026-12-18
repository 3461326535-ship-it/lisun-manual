jQuery(function ($) {
    'use strict';
    var $root = $('#lisun-share');
    var nonce = $root.attr('data-nonce');
    var LISUN_PWD_PREFIX = $root.attr('data-prefix');
    var manualFallbackUrl = $root.attr('data-manual-url') || (window.location.origin + '/manual/');
    // ====== 产品型号多选（AJAX 搜索，只读不可新建） ======
    var allTags = [];
    var selectedModels = [];

    $.post(ajaxurl, { action: 'lisun_get_manual_tags', _nonce: nonce }, function (res) {
        if (res.success) { allTags = res.data; }
    });

    function renderModelTags() {
        var $container = $('#lisun-model-tags');
        var $hidden = $('#lisun-customer-models');
        $container.empty();
        $hidden.empty();
        selectedModels.forEach(function (m, idx) {
            $('<span class="lisun-model-chip">').text(m.name)
                .append($('<button type="button" class="lisun-model-remove" aria-label="移除型号">×</button>').attr('data-idx', idx))
                .appendTo($container);
            $hidden.append(new Option('', m.id || m.slug, true, true));
        });
    }

    function getModelValues() {
        return selectedModels.map(function (m) { return m.id || m.slug; });
    }

    $('#lisun-model-tags').on('click', '.lisun-model-remove', function () {
        selectedModels.splice($(this).data('idx'), 1);
        renderModelTags();
    });

    // 搜索输入 + 逗号/回车自动选中
    var searchTimer;
    $('#lisun-model-search').on('input keydown', function (e) {
        if (e.type === 'keydown' && e.key === 'Enter') {
            e.preventDefault();
            var val = $(this).val().trim();
            if (!val) return;
            var exact = allTags.filter(function (t) { return !selectedModels.some(function(m){return m.slug===t.slug;}) && t.name.toLowerCase()===val.toLowerCase(); })[0];
            if (!exact) exact = allTags.filter(function (t) { return !selectedModels.some(function(m){return m.slug===t.slug;}) && t.slug.toLowerCase()===val.toLowerCase(); })[0];
            if (exact) { selectedModels.push(exact); renderModelTags(); $(this).val(''); }
            $('#lisun-model-dropdown').hide();
            return;
        }
        clearTimeout(searchTimer);
        var q = $(this).val().trim();
        var parts = q.split(',');
        var last = parts.pop().trim();
        parts.forEach(function(p){
            p = p.trim(); if (!p) return;
            var exact = allTags.filter(function(t){ return !selectedModels.some(function(m){return m.slug===t.slug;}) && t.name.toLowerCase()===p.toLowerCase(); })[0];
            if (!exact) exact = allTags.filter(function(t){ return !selectedModels.some(function(m){return m.slug===t.slug;}) && t.slug.toLowerCase()===p.toLowerCase(); })[0];
            if (exact) { selectedModels.push(exact); }
        });
        if (parts.length > 0) { $(this).val(last); renderModelTags(); }
        if (!last) { $('#lisun-model-dropdown').hide(); return; }
        searchTimer = setTimeout(function () {
            var results = allTags.filter(function (t) {
                if (selectedModels.some(function (m) { return m.slug === t.slug; })) return false;
                return t.name.toLowerCase().indexOf(last.toLowerCase()) !== -1
                    || t.slug.toLowerCase().indexOf(last.toLowerCase()) !== -1;
            }).slice(0, 15);
            var $dd = $('#lisun-model-dropdown').empty();
            if (results.length === 0) {
                $dd.append('<div class="lisun-model-noresult">无匹配结果</div>');
            } else {
                results.forEach(function (t) {
                    $('<div class="lisun-model-option">').data({slug: t.slug, name: t.name}).text(t.name).appendTo($dd);
                });
            }
            $dd.show();
        }, 200);
    });

    $('#lisun-model-dropdown').on('click', '.lisun-model-option', function () {
        var selectedSlug = $(this).data('slug');
        var selected = allTags.filter(function (t) { return t.slug === selectedSlug; })[0];
        selectedModels.push(selected || { slug: selectedSlug, name: $(this).data('name') });
        renderModelTags();
        $('#lisun-model-search').val('').focus();
        $('#lisun-model-dropdown').hide();
    });

    $(document).on('click', function (e) {
        if (!$(e.target).closest('.lisun-model-search').length) {
            $('#lisun-model-dropdown').hide();
        }
    });

    // ====== 单据类型切换 → 动态占位符 ======
    var docPrefixes = { quotation: 'QTLS', contract: 'PILS', shipping: 'EXLS/ZKLS/LS/AL033' };
    var docMaxLengths = { quotation: 12, contract: 12, shipping: 14 };
    $('#lisun-customer-doctype').on('change', function () {
        var dt = $(this).val();
        var prefix = docPrefixes[dt] || '';
        var maxLen = docMaxLengths[dt] || 14;
        var placeholder, hint;
        if (dt === 'shipping') {
            placeholder = 'EXLS / ZKLS / LS / AL033 开头';
            hint = '以 EXLS、ZKLS、LS 或 AL033 开头，最大 14 位。此单据号即为登录用户名。';
        } else if (prefix) {
            placeholder = prefix + '20260001';
            hint = '格式：' + prefix + '20xxxxxx，共 12 位。此单据号即为登录用户名。';
        } else {
            placeholder = '';
            hint = '此单据号即为登录用户名。';
        }
        $('#lisun-customer-docnumber').attr({placeholder: placeholder, maxlength: maxLen});
        $('#lisun-docnumber-hint').text(hint);
    });

    // ====== 单据号校验 ======
    function validateDocNumber(docNumber, docType) {
        if (!docNumber || docNumber.length === 0) {
            return '请输入单据号。';
        }
        // 出运明细号：EXLS/ZKLS/LS/AL033 开头，最大 14 位
        if (docType === 'shipping') {
            if (docNumber.length > 14) return '出运明细号最大 14 位。';
            var shippingPrefixes = ['AL033', 'EXLS', 'ZKLS', 'LS'];
            var matched = false;
            for (var i = 0; i < shippingPrefixes.length; i++) {
                if (docNumber.substring(0, shippingPrefixes[i].length) === shippingPrefixes[i]) {
                    matched = true;
                    break;
                }
            }
            if (!matched) return '出运明细号必须以 EXLS、ZKLS、LS 或 AL033 开头。';
            return null;
        }
        // 报价单号 / 外销合同号：前缀 + 年份，12 位
        if (docNumber.length !== 12) return '单据号必须为 12 位。';
        var prefix = docPrefixes[docType];
        if (!prefix || docNumber.substring(0, 4) !== prefix) {
            return '前 4 位必须为 ' + (prefix || '') + '。';
        }
        if (docNumber[4] !== '2' || docNumber[5] !== '0') {
            return '第 5 位必须为 2，第 6 位必须为 0。';
        }
        return null;
    }

    // ====== 类型切换 ======
    $('#lisun-customer-type').on('change', function () {
        var isPre = $(this).val() === 'pre_sale';
        $('.lisun-pre-sale-required').toggle(isPre);
    });

    $('#lisun-gen-password').on('click', function () {
        var chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';
        var pwd = '';
        var len = 12 - LISUN_PWD_PREFIX.length;
        for (var i = 0; i < len; i++) pwd += chars[Math.floor(Math.random() * chars.length)];
        $('#lisun-customer-password').val(LISUN_PWD_PREFIX + pwd);
    });

    // ====== 复制链接 ======
    $root.on('click', '.lisun-copy-auth-url', function () {
        var btn = $(this);
        var url = btn.data('url') || manualFallbackUrl;
        var orig = btn.text();
        if (navigator.clipboard) {
            navigator.clipboard.writeText(url).then(function () {
                btn.text('已复制!').css('color', '#00a32a');
                setTimeout(function () { btn.text(orig).css('color', '#2271b1'); }, 1500);
            });
        } else {
            var ta = document.createElement('textarea');
            ta.value = url;
            ta.style.position = 'fixed'; ta.style.left = '-9999px';
            document.body.appendChild(ta);
            ta.select();
            document.execCommand('copy');
            document.body.removeChild(ta);
            btn.text('已复制!').css('color', '#00a32a');
            setTimeout(function () { btn.text(orig).css('color', '#2271b1'); }, 1500);
        }
    });

    // ====== 一次复制链接、账号、密码 ======
    $root.on('click', '.lisun-copy-all', function () {
        var btn = $(this);
        var url = btn.data('url') || manualFallbackUrl;
        var username = btn.data('username') || '';
        var password = btn.attr('data-password') || '';
        if (!password) {
            alert('该账号没有可复制的明文密码，请先重置密码。');
            return;
        }
        var text = url + '\nUser: ' + username + '\nPassword: ' + password;
        var orig = btn.text();
        var copied = function () {
            btn.text('已复制!').css('color', '#00a32a');
            setTimeout(function () { btn.text(orig).css('color', '#2271b1'); }, 1500);
        };
        if (navigator.clipboard) {
            navigator.clipboard.writeText(text).then(copied);
        } else {
            var ta = document.createElement('textarea');
            ta.value = text;
            ta.style.position = 'fixed'; ta.style.left = '-9999px';
            document.body.appendChild(ta);
            ta.select();
            document.execCommand('copy');
            document.body.removeChild(ta);
            copied();
        }
    });

    // ====== 点击复制密码 / 用户名 ======
    $('#lisun-customer-table').on('click', '.lisun-password-text, .lisun-copy-text', function () {
        var text = $(this).text().trim();
        if (!text || text.indexOf('••••••') === 0) return;
        var $el = $(this);
        if (navigator.clipboard) {
            navigator.clipboard.writeText(text).then(function () {
                var origTitle = $el.attr('title');
                $el.attr('title', '已复制!').css('background', '#d4edda');
                setTimeout(function () { $el.attr('title', origTitle).css('background', ''); }, 1500);
            });
        } else {
            var ta = document.createElement('textarea');
            ta.value = text;
            ta.style.position = 'fixed'; ta.style.left = '-9999px';
            document.body.appendChild(ta);
            ta.select();
            document.execCommand('copy');
            document.body.removeChild(ta);
            var origTitle = $el.attr('title');
            $el.attr('title', '已复制!').css('background', '#d4edda');
            setTimeout(function () { $el.attr('title', origTitle).css('background', ''); }, 1500);
        }
    });

    function panel(name, size) {
        var el = document.getElementById('share-' + name);
        return {name: name, el: el, form: el.querySelector('form.lisun-filter-bar'), size: size,
            page: 1, filters: {}, scroll: 0, loaded: false, request: null};
    }
    var accounts = panel('accounts', 20), logs = panel('logs', 50), active = accounts;
    var $editor = $('#lisun-customer-form'), baseline = null, saving = false, editScroll = 0;
    $editor.appendTo('#share-add-slot');

    function pager(p, total) {
        p.total = total;
        var pages = Math.max(1, Math.ceil(total / p.size));
        $(p.el).find('.share-pager').each(function () {
            var $bar = $(this).empty();
            $('<span aria-live="polite">').text('共 ' + total + ' 条').appendTo($bar);
            var size = $('<select aria-label="每页条数">').appendTo($bar);
            [20, 50, 100].forEach(function (n) { size.append(new Option(n + ' 条/页', n)); });
            size.val(p.size);
            function button(text, target, disabled) {
                $('<button type="button" class="button">').text(text).data('page', target)
                    .prop('disabled', disabled).appendTo($bar);
            }
            button('上一页', p.page - 1, p.page <= 1);
            $('<input type="number" min="1" aria-label="当前页，回车跳转">').attr('max', pages).val(p.page).appendTo($bar);
            $('<span>').text('/ ' + pages + ' 页').appendTo($bar);
            button('下一页', p.page + 1, p.page >= pages);
        });
    }

    function logOptions(data) {
        ['user', 'model', 'title'].forEach(function (key) {
            var list = key === 'title' ? logs.form.elements.title : document.getElementById('share-' + key + 's');
            var value = list.value;
            list.replaceChildren();
            if (key === 'title') list.appendChild(new Option('全部页面', ''));
            (data[key + 's'] || []).forEach(function (item) { list.appendChild(new Option(item, item)); });
            if (key === 'title' && value) list.value = value;
        });
    }

    function load(p, y) {
        if (p.request) p.request.abort();
        var $panel = $(p.el), $body = $panel.find('table.wp-list-table > tbody');
        p.loaded = false;
        $panel.attr('aria-busy', 'true');
        $panel.find('.share-pager').text('加载中…');
        function error(message) {
            $body.empty();
            $panel.find('.share-pager').text(message || '加载失败，请重试。')
                .append('<button type="button" class="button share-retry">重试</button>');
        }
        p.request = $.post(ajaxurl, $.extend({}, p.filters, {
            action: 'lisun_share_list', _nonce: nonce, panel: p.name, page: p.page, size: p.size
        })).done(function (res) {
            if (!res.success) return error(res.data && res.data.message);
            var data = res.data;
            p.page = Number(data.page);
            p.size = Number(data.size);
            if (p === logs) logOptions(data);
            $body.html(data.html);
            var headers = $panel.find('.wp-list-table > thead th');
            $body.children().each(function () {
                $(this).children('td:not([colspan])').each(function (index) {
                    this.dataset.label = headers.eq(index).text();
                });
            });
            pager(p, data.total);
            p.loaded = true;
            if (active === p && y != null) window.scrollTo(0, y);
        }).fail(function (_, status) {
            if (status !== 'abort') error();
        }).always(function () {
            p.request = null;
            $panel.removeAttr('aria-busy');
        });
    }

    function snapshot() {
        return JSON.stringify([$editor.find('input, select').map(function () { return $(this).val(); }).get(), getModelValues()]);
    }
    function dirty() { return baseline !== null && baseline !== snapshot(); }
    function closeEditor() {
        baseline = null;
        clearTimeout(searchTimer);
        $('#lisun-model-dropdown').hide();
        $editor.hide().appendTo('#share-add-slot');
        $('.share-edit-row').remove();
        $('.share-editing').removeClass('share-editing');
    }
    function leaveEditor() {
        if (saving || accounts.request) return false;
        if (dirty() && !window.confirm('有未保存的修改，确定放弃吗？')) return false;
        closeEditor();
        return true;
    }
    $(window).on('beforeunload', function (event) {
        if (dirty() || saving) { event.preventDefault(); event.originalEvent.returnValue = ''; }
    });
    function switchTo(p, user) {
        if (p === active || (active === accounts && !leaveEditor())) return;
        active.scroll = window.scrollY;
        active.el.hidden = true;
        active = p;
        p.el.hidden = false;
        $root.find('[data-tab]').each(function () {
            var on = this.dataset.tab === p.name;
            $(this).toggleClass('nav-tab-active', on).attr('aria-pressed', String(on));
        });
        if (user) {
            logs.form.reset();
            logs.form.elements.user.value = user;
            logs.filters = {user: user};
            logs.page = 1;
            logs.scroll = 0;
            logs.loaded = false;
            $(logs.el).find('tbody').empty();
        }
        window.scrollTo(0, p.scroll);
        if (!p.loaded) load(p, p.scroll);
    }
    $root.on('click', '[data-tab], #share-back', function () {
        switchTo(this.dataset.tab === 'logs' ? logs : accounts);
    }).on('click', '.share-visits', function () {
        switchTo(logs, $(this).closest('tr').attr('data-username'));
    });

    function changePage(page, size) {
        if (active === accounts && !leaveEditor()) { pager(accounts, accounts.total); return; }
        active.page = page;
        active.size = size;
        load(active, 0);
    }
    $root.on('click', '.share-retry', function () { load(active, 0); })
        .on('click', '.share-pager button:not(.share-retry)', function () { changePage($(this).data('page'), active.size); })
        .on('change', '.share-pager select', function () { changePage(1, Number(this.value)); })
        .on('keydown', '.share-pager input', function (e) {
            if (e.key === 'Enter' && this.value && this.checkValidity()) changePage(Number(this.value), active.size);
        });
    function filter(p) {
        var fields = Object.fromEntries(new FormData(p.form));
        if (fields.from && fields.to && fields.from > fields.to) return alert('开始日期不能晚于结束日期。');
        if (p === accounts && !leaveEditor()) {
            ['type', 'visited'].forEach(function (key) { p.form.elements[key].value = p.filters[key] || ''; });
            return;
        }
        p.filters = fields;
        p.page = 1;
        load(p, 0);
    }
    [accounts, logs].forEach(function (p) {
        $(p.form).on('submit', function (e) { e.preventDefault(); filter(p); })
            .on('change', 'select', function () { filter(p); })
            .on('click', '[type=reset]', function (e) {
                e.preventDefault();
                if (p === accounts && !leaveEditor()) return;
                p.form.reset();
                filter(p);
            });
    });
    $(logs.form).on('click', '[data-from]', function () {
        logs.form.elements.from.value = this.dataset.from;
        logs.form.elements.to.value = logs.form.querySelector('[data-from]').dataset.from;
        filter(logs);
    });

    $root.on('click', '.lisun-edit-customer, #lisun-add-customer-btn', function () {
        if (!leaveEditor()) return;
        editScroll = window.scrollY;
        var row = $(this).closest('tr'), username = row.attr('data-username') || '';
        var type = row.attr('data-type') || ($('#lisun-customer-type option').length === 2 ? $('#lisun-customer-type option:last').val() : '');
        if (username) {
            var $tr = $('<tr class="share-edit-row"><td colspan="10"></td></tr>').insertAfter(row.addClass('share-editing'));
            $editor.appendTo($tr.children());
        }
        $('#lisun-edit-username, #lisun-customer-docnumber').val(username);
        $('#lisun-serial-row').toggle(!!username);
        $('#lisun-customer-serial').val(row.find('td:first').text());
        $('#lisun-customer-type').val(type).trigger('change');
        selectedModels = JSON.parse(row.attr('data-models') || '[]');
        renderModelTags();
        $('#lisun-customer-doctype').val(row.attr('data-doctype') || '').trigger('change');
        $('#lisun-customer-password, #lisun-model-search').val('');
        $('#share-password-hint').text(username ? '留空则保留原密码。' : '留空则自动生成 12 位随机密码。');
        $('#lisun-customer-note').val(row.attr('data-note') || '');
        $editor.find('h3').text(username ? '编辑账号 · ' + username : '添加账号');
        $('#lisun-save-customer-btn').text(username ? '保存修改' : '创建账号');
        $editor.show();
        baseline = snapshot();
        if ($editor[0].getBoundingClientRect().top > window.innerHeight - 140) $editor[0].scrollIntoView({block: 'start'});
    });
    $('#lisun-cancel-customer-btn').on('click', leaveEditor);

    function refreshAccounts(y) {
        logs.loaded = false;
        // Renaming/deleting an account changes its resolved log owner name.
        // Do not leave the log tab filtering on the old username.
        logs.filters = {};
        logs.form.reset();
        if (logs.request) logs.request.abort();
        load(accounts, y);
    }
    function mutate(params, done) {
        if (saving || accounts.request) return;
        saving = true;
        var $controls = $(accounts.el).find(':input:enabled').prop('disabled', true);
        var upload = params instanceof FormData;
        $.ajax({url: ajaxurl, type: 'POST', data: params, processData: !upload,
            contentType: upload ? false : 'application/x-www-form-urlencoded; charset=UTF-8'})
            .always(function () { saving = false; $controls.prop('disabled', false); })
            .done(function (res) {
                if (res.success) done(res.data || {});
                else alert((res.data && res.data.message) || '操作失败。');
            }).fail(function () { alert('请求失败，请确认网络连接后重试。'); });
    }
    $root.on('click', '.lisun-delete-customer, .lisun-reset-password', function () {
        var username = this.dataset.username, remove = $(this).hasClass('lisun-delete-customer');
        if (!confirm(remove ? '确定删除账号 ' + username + '？' : '确定重置 ' + username + ' 的密码？旧密码将立即失效。') || !leaveEditor()) return;
        var y = window.scrollY;
        mutate({action: remove ? 'lisun_delete_customer' : 'lisun_reset_customer_password', username: username, _nonce: nonce}, function (data) {
            if (!remove && data.password && navigator.clipboard) navigator.clipboard.writeText(data.password).catch(function () {});
            refreshAccounts(y);
        });
    });
    $('#lisun-customer-csv-input').on('change', function () {
        var file = this.files[0];
        this.value = '';
        if (!file || !leaveEditor()) return;
        var data = new FormData();
        data.append('action', 'lisun_import_customers_csv');
        data.append('csv_file', file);
        data.append('_nonce', nonce);
        mutate(data, function (result) {
            alert('导入完成：' + result.imported + ' 个，跳过：' + result.skipped);
            refreshAccounts(0);
        });
    });
    load(accounts);

    // ====== 创建/编辑账号 ======
    $('#lisun-save-customer-btn').on('click', function () {
        var editUser = $('#lisun-edit-username').val();
        var type = $('#lisun-customer-type').val();
        var models = getModelValues();
        var docType = $('#lisun-customer-doctype').val();
        var docNumber = $('#lisun-customer-docnumber').val().trim();
        var password = $('#lisun-customer-password').val().trim();
        var note = $('#lisun-customer-note').val().trim();

        if (!type) { alert('请选择类型。'); return; }
        if (!docType) { alert('请选择单据类型。'); return; }
        if (!docNumber) { alert('请输入单据号。'); return; }
        var docError = validateDocNumber(docNumber, docType);
        if (docError) { alert(docError); return; }
        if (type === 'pre_sale' && models.length === 0) {
            alert('售前客户至少选择一个产品型号。');
            return;
        }

        var action = editUser ? 'lisun_save_customer' : 'lisun_add_customer';
        var params = {
            action: action,
            type: type,
            product_models: models,
            doc_type: docType,
            doc_number: docNumber,
            password: password,
            note: note,
            _nonce: nonce
        };

        if (editUser) {
            params.old_username = editUser;
        }

        mutate(params, function (data) {
            closeEditor();
            if (!editUser) {
                alert('账号 ' + data.username + ' 创建成功！\n密码：' + data.password);
                accounts.form.reset();
                accounts.page = 1;
                accounts.filters = {};
            }
            refreshAccounts(editUser ? editScroll : 0);
        });
    });
});
