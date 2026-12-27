<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} | 2pets</title>
    <meta name="description" content="{{ $description }}">
    <link rel="canonical" href="{{ $publicUrl }}">
    <meta property="og:type" content="profile">
    <meta property="og:site_name" content="2pets">
    <meta property="og:locale" content="pt_BR">
    {{-- Aponta para esta página, não para o app: o Facebook relê as tags no endereço de `og:url`. --}}
    <meta property="og:url" content="{{ $shareUrl }}">
    <meta property="og:title" content="{{ $title }}">
    <meta property="og:description" content="{{ $description }}">
    @if ($image)
        <meta property="og:image" content="{{ $image }}">
        <meta property="og:image:alt" content="{{ $title }}">
        <meta name="twitter:image" content="{{ $image }}">
    @endif
    <meta name="twitter:card" content="{{ $image ? 'summary_large_image' : 'summary' }}">
    <meta name="twitter:title" content="{{ $title }}">
    <meta name="twitter:description" content="{{ $description }}">
    <meta http-equiv="refresh" content="0;url={{ $publicUrl }}">
</head>
<body>
    <h1>{{ $title }}</h1>
    <p>{{ $description }}</p>
    <p><a href="{{ $publicUrl }}">Abrir o perfil no 2pets</a></p>
</body>
</html>
