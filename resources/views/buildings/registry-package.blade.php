<!DOCTYPE html>
<html lang="bg"><head><meta charset="utf-8"><title>{{ __('buildings.package.title') }}</title>@include('assemblies.pdf._style')</head>
<body>
    {{-- 1. the covering notice, 2. the sheet of the data of чл. 47е, 3. the protocol of the election as a copy to certify --}}
    @include('buildings._registry-cover')
    <div style="page-break-before: always"></div>
    @include('buildings._registry-sheet')
    @if($assembly)
        <div style="page-break-before: always"></div>
        @include('assemblies.pdf._protocol')
    @endif
</body></html>
