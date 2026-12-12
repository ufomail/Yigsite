/**
 * 登录页登录逻辑（2026-11-12 批次 1 改造）
 *
 * 采用方案对应：S8 登录（居中卡，已有）+ I1 提示（行内为主）+ G7 提交忙态。
 * 本次只改"反馈"，不动视觉结构：
 *   ① 提交中禁用按钮并改文案「登录中…」，防连点重复提交；
 *   ② 失败改为表单内常驻一条错误（toast 3 秒后消失，用户回看时不知道错在哪），
 *      同时刷新验证码、聚焦密码框；
 *   ③ 网络异常（$ax 的 error 回调）也走同一条行内提示，不再静默；
 *   ④ 登录成功保持忙态直到跳转，避免跳转前的连点。
 *
 * 共享范围：`app/{sys,admin,layadmin?}/view/login/index.html` 都引本文件；
 * 页面差异（验证码开关 CAPTCHA_ENABLED、按钮 id）由本文件做存在性判断，不写死。
 *
 * 为什么不引入新的登录页结构：三条采用决策都没有要求改版式，
 * 锁定策略（D5）默认关闭且需服务端计数，放后续批次。
 */

/** 提交锁（全局，防连点；页面只有一个登录按钮） */
window.__loginBusy = false;

/** 取登录按钮（两套登录页都用 id=login） */
function loginButton() {
    return document.getElementById('login');
}

/** 行内错误容器：首次使用时插到提交按钮所在 form-item 之前 */
function loginErrorBox() {
    var box = document.getElementById('login-error');
    if (box) { return box; }
    var btn = loginButton();
    if (!btn) { return null; }
    var item = btn.closest ? btn.closest('.layui-form-item') : null;
    box = document.createElement('div');
    box.id = 'login-error';
    box.className = 'login-error';
    box.setAttribute('role', 'alert');
    if (item && item.parentNode) {
        item.parentNode.insertBefore(box, item);
    } else {
        document.body.appendChild(box);
    }
    return box;
}

/** 显示行内错误（空串 = 清空并隐藏） */
function loginSetError(msg) {
    var box = loginErrorBox();
    if (!box) { return; }
    if (!msg) {
        box.style.display = 'none';
        box.textContent = '';
        return;
    }
    box.textContent = msg;
    box.style.display = 'block';
}

/** 提交忙态：禁用 + 改文案；失败后恢复原文案 */
function loginSetBusy(on) {
    window.__loginBusy = !!on;
    var btn = loginButton();
    if (!btn) { return; }
    if (on) {
        btn.setAttribute('data-login-text', btn.textContent);
        btn.disabled = true;
        btn.textContent = '登录中…';
    } else {
        btn.disabled = false;
        btn.textContent = btn.getAttribute('data-login-text') || '登陆';
    }
}

/** 刷新验证码（加时间戳，避免浏览器复用旧图） */
function loginRefreshCaptcha() {
    var img = document.getElementById('img');
    if (!img || typeof VERIFY_URL === 'undefined') { return; }
    img.src = VERIFY_URL + (VERIFY_URL.indexOf('?') >= 0 ? '&' : '?') + 't=' + new Date().getTime();
}

/**
 * 登录提交
 * 返回 false 只为兼容 onclick="login()" 的默认行为（不提交表单）。
 */
function login() {
    if (window.__loginBusy) { return false; }

    var username = $.trim($('#username').val() || '');
    var password = $('#password').val() || '';
    var verify = $.trim($('#verify').val() || '');

    if (!username || !password) {
        loginSetError('请输入用户名和密码');
        (!username ? $('#username') : $('#password')).focus();
        return false;
    }

    // 验证码必填校验：应用通过 CAPTCHA_ENABLED=false（登录页模板注入）显式关闭后跳过
    if (window.CAPTCHA_ENABLED !== false && !verify) {
        loginSetError('请输入验证码');
        $('#verify').focus();
        return false;
    }

    loginSetError('');
    loginSetBusy(true);

    var ajax = new $ax(LOGIN_URL, function (data) {
        if (data && data.code === 1) {
            // 成功：保持忙态直到跳转（跳转前再点也不会重复提交）
            if (typeof Feng !== 'undefined') { Feng.success(data.msg || '登录成功'); }
            window.location.href = data.url;
            return;
        }
        loginSetBusy(false);
        loginSetError((data && data.msg) || '登录失败，请重试');
        loginRefreshCaptcha();
        $('#password').focus().select();
    }, function () {
        // 网络/服务端异常：旧实现这里没回调，表现为"按钮点了没反应"
        loginSetBusy(false);
        loginSetError('网络异常，请稍后重试');
        loginRefreshCaptcha();
    });

    ajax.set('username', username);
    ajax.set('password', password);
    ajax.set('verify', verify);

    // $ax 默认 async:false（同步请求），直接发会占住主线程、忙态来不及绘制；
    // 双 rAF 先让「登录中…」画出来，再提交（与 gtsys-action.js::submitBusy 同做法）。
    if (window.requestAnimationFrame) {
        window.requestAnimationFrame(function () {
            window.requestAnimationFrame(function () { ajax.start(); });
        });
    } else {
        setTimeout(function () { ajax.start(); }, 30);
    }
    return false;
}

/* 回车提交：忙态期间忽略（否则会叠第二个请求） */
document.onkeydown = function (e) {
    var ev = window.event || e;
    if (ev && ev.keyCode === 13) {
        login();
    }
};
