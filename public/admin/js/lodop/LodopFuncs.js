var CreatedOKLodop7766 = null;

//====判断是否需要安装CLodop云打印服务器:====
function needCLodop() {
    try {
        var ua = navigator.userAgent;
        if (ua.match(/Windows\sPhone/i) != null) return true;
        if (ua.match(/iPhone|iPod/i) != null) return true;
        if (ua.match(/Android/i) != null) return true;
        if (ua.match(/Edge\D?\d+/i) != null) return true;

        var verTrident = ua.match(/Trident\D?\d+/i);
        var verIE = ua.match(/MSIE\D?\d+/i);
        var verOPR = ua.match(/OPR\D?\d+/i);
        var verFF = ua.match(/Firefox\D?\d+/i);
        var x64 = ua.match(/x64/i);
        if ((verTrident == null) && (verIE == null) && (x64 !== null))
            return true; else
            if (verFF !== null) {
                verFF = verFF[0].match(/\d+/);
                if ((verFF[0] >= 42) || (x64 !== null)) return true;
            } else
                if (verOPR !== null) {
                    verOPR = verOPR[0].match(/\d+/);
                    if (verOPR[0] >= 32) return true;
                } else
                    if ((verTrident == null) && (verIE == null)) {
                        var verChrome = ua.match(/Chrome\D?\d+/i);
                        if (verChrome !== null) {
                            verChrome = verChrome[0].match(/\d+/);
                            if (verChrome[0] >= 42) return true;
                        };
                    };
        return false;
    } catch (err) { return true; };
};

//====页面引用CLodop云打印必须的JS文件：====
if (needCLodop()) {
    var head = document.head || document.getElementsByTagName("head")[0] || document.documentElement;
    var oscript = document.createElement("script");
    oscript.src = "http://localhost:8000/CLodopfuncs.js?priority=1";
    head.insertBefore(oscript, head.firstChild);

    //引用双端口(8000和18000）避免其中某个被占用：
    oscript = document.createElement("script");
    oscript.src = "http://localhost:18000/CLodopfuncs.js?priority=0";
    head.insertBefore(oscript, head.firstChild);
};

//====获取LODOP对象的主过程：====
function getLodop(oOBJECT, oEMBED) {
	var commonstrCLodop = '<div class="displayW margint30"><div style="width: 40%;"class="marginb20"><div class="displayA marginb10"><h1 class="marginr8">1</h1><div>点击下方“下载打印控件”按钮下载控件。为方便操作，建议您下载控件到桌面。</div></div><img width="289"height="152"src="/static/img/print/printControl1.png"alt=""/></div><div class="marginl20 marginb20"><div class="displayA marginb10"><h1 class="marginr8">2</h1><div>安装打印控件。请务必选中开启自启动的选项。</div></div><img width="380"height="152"src="/static/img/print/printControl2.png"alt=""/></div><div><div class="displayA marginb10"><h1 class="marginr8">3</h1><div>确认是否安装成功，并确认打印控件是否成功启动（图一）。确认控件是否开启方法：在右下角有c-lodop小图标，即为成功开启（图二）。</div></div><img width="289"height="152"src="/static/img/print/printControl3.png"alt=""/><img width="289"height="152"class="marginl80"src="/static/img/print/printControl4.png"alt=""/></div></div><div class="txtCenter"><a href="https://www.lodop.net/download/Lodop6.226_Clodop6.603.zip"target="_self"><button class="blueBtn">下载打印控件</button></a></div>';
	
    var strHtmInstall = "<font color='#F00000'>打印控件未安装!点击这里<a href='/static/js/lodop/install_lodop32.exe' target='_self'>执行安装</a>,安装后请刷新页面或重新进入。</font>"+commonstrCLodop;
    var strHtmUpdate = "<font color='#F00000'>打印控件需要升级!点击这里<a href='/static/js/lodop/install_lodop32.exe' target='_self'>执行升级</a>,升级后请重新进入。</font>"+commonstrCLodop;
    var strHtm64_Install = "<font color='#F00000'>打印控件未安装!点击这里<a href='/static/js/lodop/install_lodop64.exe' target='_self'>执行安装</a>,安装后请刷新页面或重新进入。</font>"+commonstrCLodop;
    var strHtm64_Update = "<font color='#F00000'>打印控件需要升级!点击这里<a href='/static/js/lodop/install_lodop64.exe' target='_self'>执行升级</a>,升级后请重新进入。</font>"+commonstrCLodop;
    var strHtmFireFox = "<font color='#F00000'>（注意：如曾安装过Lodop旧版附件npActiveXPLugin,请在【工具】->【附加组件】->【扩展】中先卸它）</font>"+commonstrCLodop;
    var strHtmChrome = "<font color='#F00000'>(如果此前正常，仅因浏览器升级或重安装而出问题，需重新执行以上安装）</font>"+commonstrCLodop;
    var strCLodopInstall = "<font color='#F00000'>CLodop云打印服务(localhost本地)未安装启动!点击这里<a href='/static/js/lodop/CLodop_Setup_for_Win32NT.exe' target='_self'>执行安装</a>,安装后请刷新页面。</font>"+commonstrCLodop;
    
	var strCLodopUpdate = "<font color='#F00000'>CLodop云打印服务需升级!点击这里<a href='/static/js/lodop/CLodop_Setup_for_Win32NT.exe' target='_self'>执行升级</a>,升级后请刷新页面。</font>"+commonstrCLodop;
    var LODOP;
    try {
        var isIE = (navigator.userAgent.indexOf('MSIE') >= 0) || (navigator.userAgent.indexOf('Trident') >= 0);
        if (needCLodop()) {
            try { LODOP = getCLodop(); } catch (err) { };
            if (!LODOP && document.readyState !== "complete") { alert("C-Lodop没准备好，请稍后再试！"); return; };
            if (!LODOP) {
                if (isIE) Feng.infoDetail("打印控件安装",strCLodopInstall); else//document.write(strCLodopInstall); else
                    Feng.infoDetail("打印控件安装",strCLodopInstall);//document.documentElement.innerHTML = strCLodopInstall + document.documentElement.innerHTML;
                return;
            } else {

                if (CLODOP.CVERSION < "3.0.0.8") {
                    if (isIE) Feng.infoDetail("打印控件",strCLodopUpdate); else//document.write(strCLodopUpdate); else
                        Feng.infoDetail("打印控件",strCLodopUpdate);
                    //  document.documentElement.innerHTML = strCLodopUpdate + document.documentElement.innerHTML;
                };
                if (oEMBED && oEMBED.parentNode) oEMBED.parentNode.removeChild(oEMBED);
                if (oOBJECT && oOBJECT.parentNode) oOBJECT.parentNode.removeChild(oOBJECT);
            };
        } else {
            var is64IE = isIE && (navigator.userAgent.indexOf('x64') >= 0);
            //=====如果页面有Lodop就直接使用，没有则新建:==========
            if (oOBJECT != undefined || oEMBED != undefined) {
                if (isIE) LODOP = oOBJECT; else LODOP = oEMBED;
            } else if (CreatedOKLodop7766 == null) {
                LODOP = document.createElement("object");
                LODOP.setAttribute("width", 0);
                LODOP.setAttribute("height", 0);
                LODOP.setAttribute("style", "position:absolute;left:0px;top:-100px;width:0px;height:0px;");
                if (isIE) LODOP.setAttribute("classid", "clsid:2105C259-1E0C-4534-8141-A753534CB4CA");
                else LODOP.setAttribute("type", "application/x-print-lodop");
                document.documentElement.appendChild(LODOP);
                CreatedOKLodop7766 = LODOP;
            } else LODOP = CreatedOKLodop7766;
            //=====Lodop插件未安装时提示下载地址:==========
            if ((LODOP == null) || (typeof (LODOP.VERSION) == "undefined")) {
                if (navigator.userAgent.indexOf('Chrome') >= 0)
                    Feng.infoDetail("打印控件",strHtmChrome);
                // document.documentElement.innerHTML = strHtmChrome + document.documentElement.innerHTML;
                if (navigator.userAgent.indexOf('Firefox') >= 0)
                    Feng.infoDetail("打印控件",strHtmFireFox);
                //document.documentElement.innerHTML = strHtmFireFox + document.documentElement.innerHTML;
                // if (is64IE) document.write(strHtm64_Install); else
                //    if (isIE) document.write(strHtmInstall); else
                //     document.documentElement.innerHTML = strHtmInstall + document.documentElement.innerHTML;
                if (is64IE) Feng.infoDetail("打印控件",strHtm64_Install); else
                    if (isIE) Feng.infoDetail("打印控件",strHtmInstall); else
                        Feng.infoDetail("打印控件",strHtmInstall);
                return LODOP;
            };
        };
        if (LODOP.VERSION < "6.2.2.0") {
            if (!needCLodop()) {
                /*
                if (is64IE) document.write(strHtm64_Update); else
                    if (isIE) document.write(strHtmUpdate); else
                        document.documentElement.innerHTML = strHtmUpdate + document.documentElement.innerHTML;*/
                if (is64IE) Feng.infoDetail("打印控件",strHtm64_Update); else
                    if (isIE) Feng.infoDetail("打印控件",strHtmUpdate); else
                        Feng.infoDetail("打印控件",strHtmUpdate);
            };
            return LODOP;
        };
        //===如下空白位置适合调用统一功能(如注册语句、语言选择等):===

        //===========================================================
        return LODOP;
    } catch (err) { alert("getLodop出错:" + err); };
};

