(function (wp, $) {
    'use strict';
    var View = wp && wp.media && wp.media.view && wp.media.view.ImageDetails;
    if (!View || !View.prototype.postRender || View.prototype.lisunIconReady) return;
    var original = View.prototype.postRender;
    View.prototype.lisunIconReady = true;
    View.prototype.postRender = function () {
        var result = original.apply(this, arguments);
        var view = this;
        var field = view.$('input[data-setting="extraClasses"]');
        var target = view.$('.column-settings .setting-group').first();
        if (!field.length || !target.length || view.$('.lisun-inline-choice').length) return result;
        var row = $('<div class="lisun-inline-choice setting-group"/>').css({clear:'both',padding:'4px 0 16px'});
        var input = $('<input type="checkbox">').css({margin:0});
        var label = $('<label/>').css({display:'inline-flex',alignItems:'center',gap:'8px',minHeight:'24px',cursor:'pointer'}).append(input, document.createTextNode(' 作为行内图标'));
        row.append(label).insertBefore(target);
        function classes() {
            return String(field.val() || '').split(/\s+/).filter(Boolean);
        }
        function sync() {
            input.prop('checked', classes().indexOf('lisun-force-inline') !== -1);
        }
        field.on('input.lisunIcon change.lisunIcon', sync);
        input.on('change', function () {
            var checked = this.checked;
            var names = classes().filter(function (name) {
                return name !== 'lisun-force-inline' && (!checked || name !== 'lisun-force-large');
            });
            if (checked) names.push('lisun-force-inline');
            var value = names.join(' ');
            field.val(value).trigger('change');
            view.model.set('extraClasses', value);
        });
        sync();
        return result;
    };
})(window.wp, window.jQuery);
