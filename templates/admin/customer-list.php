<?php
/**
 * 分享管理页面
 */

if (!defined('ABSPATH')) {
    exit;
}

$user_customer_type = Lisun_Manual_Customer::get_user_customer_type(); // 当前用户可管理的类型
$today = current_datetime();
?>
<div class="wrap" id="lisun-share" data-nonce="<?php echo esc_attr(wp_create_nonce('lisun_manual_nonce')); ?>"
     data-prefix="<?php echo get_option('lisun_page_lang', 'zh') === 'en' ? 'EN' : 'CN'; ?>"
     data-manual-url="<?php echo esc_attr(home_url('/manual/')); ?>">
    <h1>分享管理</h1>
    <nav class="nav-tab-wrapper" aria-label="分享管理">
        <button type="button" class="nav-tab nav-tab-active" data-tab="accounts" aria-controls="share-accounts" aria-pressed="true">基础信息</button>
        <button type="button" class="nav-tab" data-tab="logs" aria-controls="share-logs" aria-pressed="false">访问日志</button>
    </nav>
    <section id="share-accounts" aria-label="基础信息">
    <!-- 操作栏 -->
    <div class="lisun-table-actions">
        <div>
            <button type="button" class="button button-primary" id="lisun-add-customer-btn">
                添加账号
            </button>
            <label class="button" for="lisun-customer-csv-input">
                批量导入 CSV
            </label>
            <input type="file" id="lisun-customer-csv-input" accept=".csv" style="display:none;">
        </div>
    </div>

    <div id="share-add-slot"></div>
    <!-- 添加/编辑表单 -->
    <div id="lisun-customer-form" style="display:none; border:1px solid #ddd; padding:20px; margin-bottom:15px; border-radius:4px;">
        <h3 style="margin-top:0;">添加客户</h3>
        <table class="form-table">
            <!-- 序号 (只读) -->
            <tr id="lisun-serial-row" style="display:none;">
                <th><label>序号</label></th>
                <td><input type="text" id="lisun-customer-serial" class="regular-text" readonly style="background:#f0f0f0;"></td>
            </tr>

            <!-- 类型 -->
            <tr>
                <th><label for="lisun-customer-type">类型 <span style="color:red;">*</span></label></th>
                <td>
                    <select id="lisun-customer-type" style="width:240px;">
                        <option value="">— 请选择 —</option>
                        <?php if (!$user_customer_type || $user_customer_type === 'both' || $user_customer_type === 'pre_sale'): ?>
                        <option value="pre_sale">售前</option>
                        <?php endif; ?>
                        <?php if (!$user_customer_type || $user_customer_type === 'both' || $user_customer_type === 'after_sale'): ?>
                        <option value="after_sale">售后</option>
                        <?php endif; ?>
                    </select>
                </td>
            </tr>

            <!-- 产品型号（多选 + 搜索，只读不可新建） -->
            <tr id="lisun-models-row">
                <th><label>产品型号 <span class="lisun-pre-sale-required" style="color:red;display:none;">*</span></label></th>
                <td>
                    <div class="lisun-model-select-wrap" style="max-width:520px;">
                        <div class="lisun-model-search">
                            <input type="text" id="lisun-model-search" placeholder="搜索产品型号..." autocomplete="off" style="width:100%;height:32px;">
                            <div class="lisun-model-dropdown" id="lisun-model-dropdown" style="display:none;"></div>
                        </div>
                        <div class="lisun-model-tags" id="lisun-model-tags"></div>
                        <select id="lisun-customer-models" name="product_models[]" multiple style="display:none;"></select>
                    </div>
                    <p class="description">从已有标签中选择，售前客户至少选择一个型号。</p>
                </td>
            </tr>

            <!-- 单据类型 -->
            <tr>
                <th><label for="lisun-customer-doctype">单据类型 <span style="color:red;">*</span></label></th>
                <td>
                    <select id="lisun-customer-doctype" style="width:240px;">
                        <option value="">— 请选择 —</option>
                        <option value="quotation">报价单号</option>
                        <option value="contract">外销合同号</option>
                        <option value="shipping">出运明细号</option>
                    </select>
                </td>
            </tr>

            <!-- 单据号 = 用户名 -->
            <tr>
                <th><label for="lisun-customer-docnumber">单据号 / 用户名 <span style="color:red;">*</span></label></th>
                <td>
                    <input type="text" id="lisun-customer-docnumber" class="regular-text" required maxlength="14" placeholder="请先选择单据类型" style="font-family:monospace;">
                    <p class="description" id="lisun-docnumber-hint">格式：QTLS20xxxxxx，共 12 位。此单据号即为登录用户名。</p>
                </td>
            </tr>

            <!-- 密码 -->
            <tr>
                <th><label for="lisun-customer-password">密码</label></th>
                <td>
                    <input type="text" id="lisun-customer-password" class="regular-text" style="width:240px;">
                    <button type="button" class="button" id="lisun-gen-password">随机生成</button>
                    <p class="description" id="share-password-hint">留空则自动生成 12 位随机密码。</p>
                </td>
            </tr>

            <!-- 备注 -->
            <tr>
                <th><label for="lisun-customer-note">备注</label></th>
                <td><input type="text" id="lisun-customer-note" class="regular-text"></td>
            </tr>
        </table>
        <p style="margin-top:8px;">
            <input type="hidden" id="lisun-edit-username" value="">
            <button type="button" class="button button-primary" id="lisun-save-customer-btn">创建账号</button>
            <button type="button" class="button" id="lisun-cancel-customer-btn">取消</button>
        </p>
    </div>

    <form class="lisun-filter-bar">
        <select id="lisun-filter-type" name="type" aria-label="客户类型">
            <option value="">全部类型</option>
            <?php if ($user_customer_type !== 'after_sale'): ?>
            <option value="pre_sale">售前</option>
            <?php endif; ?>
            <?php if ($user_customer_type !== 'pre_sale'): ?>
            <option value="after_sale">售后</option>
            <?php endif; ?>
        </select>
        <select name="visited" aria-label="访问状态">
            <option value="">全部访问状态</option><option value="yes">已访问</option><option value="no">未访问</option>
        </select>
        <input type="search" name="search" placeholder="用户名、产品型号或序号" aria-label="搜索账号">
        <button class="button button-primary">搜索</button>
        <button type="reset" class="button">重置</button>
    </form>
        <div class="share-pager"></div>
    <table class="wp-list-table widefat fixed striped" id="lisun-customer-table">
        <thead>
            <tr>
                <th>序号</th>
                <th>类型</th>
                <th>产品型号</th>
                <th>用户名</th>
                <th>密码</th>
                <th>创建日期</th>
                <th>初访日期</th>
                <th>最近访问</th>
                <th>访问次数</th>
                <th>操作</th>
            </tr>
        </thead>
        <tbody>
        </tbody>
    </table>
        <div class="share-pager"></div>
    </section>
    <section id="share-logs" hidden aria-label="访问日志">
        <button type="button" class="button-link" id="share-back">← 返回基础信息</button>
        <p class="description">访问次数为累计值，日志仅显示系统当前保留的记录。</p>
        <form class="lisun-filter-bar">
            <input name="user" list="share-users" autocomplete="off" placeholder="搜索并选择用户名" aria-label="用户名">
            <datalist id="share-users"></datalist>
            <input name="model" list="share-models" autocomplete="off" placeholder="搜索并选择产品型号" aria-label="产品型号">
            <datalist id="share-models"></datalist>
            <select name="title" aria-label="访问页面"><option value="">全部页面</option></select>
            <label>开始 <input type="date" name="from"></label>
            <label>结束 <input type="date" name="to"></label>
            <?php foreach ([1 => '今天', 7 => '近7天', 30 => '近30天'] as $days => $label): ?>
                <button type="button" class="button" data-from="<?php echo esc_attr($today->modify('-' . ($days - 1) . ' days')->format('Y-m-d')); ?>"><?php echo esc_html($label); ?></button>
            <?php endforeach; ?>
            <button class="button button-primary">筛选</button>
            <button type="reset" class="button">重置</button>
        </form>
        <div class="share-pager"></div>
        <table class="wp-list-table widefat fixed striped" id="lisun-log-table">
            <thead>
                <tr>
                    <th>用户</th>
                    <th>国家</th>
                    <th>城市</th>
                    <th>IP</th>
                    <th>产品型号</th>
                    <th>页面</th>
                    <th>时间</th>
                </tr>
            </thead>
            <tbody>
            </tbody>
        </table>
        <div class="share-pager"></div>
    </section>
</div>
