<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title><?php echo(config('app.app_name')); ?></title>
    <link rel="stylesheet" href="/admin/js/plugins/layui/css/layui.css">
    <style>
        .jump-wrap { width: 100%; height: 100%; display: flex; align-items: center; justify-content: center; }
        .jump-box { text-align: center; padding: 40px; }
        .jump-box .msg { font-size: 18px; margin: 20px 0; color: #333; }
        .jump-box .wait { font-size: 14px; color: #999; }
    </style>
</head>
<body>
    <div class="jump-wrap">
        <div class="jump-box">
            <div class="layui-icon <?php echo $code == 1 ? 'layui-icon-face-smile' : 'layui-icon-face-cry'; ?>" style="font-size:60px;color:<?php echo $code == 1 ? '#5FB878' : '#FF5722'; ?>"></div>
            <div class="msg"><?php echo(strip_tags($msg)); ?></div>
            <div class="wait">页面自动 <a id="href" href="<?php echo($url); ?>">跳转</a> 等待时间： <b id="wait"><?php echo($wait); ?></b></div>
        </div>
    </div>
    <script>
        (function(){
            var wait = document.getElementById('wait'),
                href = document.getElementById('href').href;
            var interval = setInterval(function(){
                var time = --wait.innerHTML;
                if(time <= 0) {
                    location.href = href;
                    clearInterval(interval);
                }
            }, 1000);
        })();
    </script>
</body>
</html>