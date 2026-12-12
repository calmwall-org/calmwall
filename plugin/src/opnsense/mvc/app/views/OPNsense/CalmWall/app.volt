{#
 # Copyright (C) 2026 calmwall-org
 # SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 #}
<!DOCTYPE html>
<html lang="{{ langcode|default('en') }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token }}">
    <title>CalmWall</title>
    {# theme before the first paint (cw/theme.js); the text must stay equal to Engine\Csp::THEME_JS #}
    <script>try{var t=localStorage.getItem('calmwall.theme');if(t==='light'||t==='dark'){document.documentElement.dataset.theme=t;}}catch(e){}</script>
    <link rel="stylesheet" href="/ui/css/calmwall/app.css?v={{ app_version }}">
    <script type="importmap">{{ importmap_json }}</script>
</head>
<body>
    {# CalmWall app: own layout, OPNsense session; talks only to /api/calmwall/... #}
    <div id="cw-app" class="cw-app" data-version="{{ app_version }}">
        <div class="cw-boot">{{ lang._('Loading CalmWall…') }}</div>
        <noscript>{{ lang._('CalmWall needs JavaScript. You can still use the full OPNsense interface.') }} <a href="/">OPNsense</a></noscript>
    </div>
    <script id="cw-strings" type="application/json">{{ strings_json }}</script>
    <script type="module" src="/ui/js/calmwall/app.js?v={{ app_version }}"></script>
</body>
</html>
