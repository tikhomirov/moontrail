<!doctype html><html lang="en"><head><meta name="csrf-token" content="{{ csrf_token() }}"><link rel="stylesheet" href="/q1c.css">@if(config('moontrail.ui_adapter')==='livewire') @livewireStyles @endif</head>
<body>@if(config('moontrail.ui_adapter')==='livewire') <livewire:moontrail-index/> @livewireScripts @else <h1>Headless consumer</h1> @endif</body></html>
