<!DOCTYPE html>
<html lang="bg"><head><meta charset="utf-8"><title>{{ $announcement->title }}</title>
<style>
    @page { margin: 60px 56px; }
    body { font-family: "DejaVu Sans", sans-serif; color: #111; }
    .tag { text-align: center; letter-spacing: 6px; font-size: 14px; color: #555; margin-bottom: 8px; }
    h1 { font-size: 30px; text-align: center; margin: 0 0 6px; }
    .where { text-align: center; color: #555; font-size: 13px; margin-bottom: 36px; }
    .body { font-size: 17px; line-height: 1.6; white-space: pre-line; }
    .foot { margin-top: 60px; font-size: 13px; color: #444; text-align: right; }
</style></head>
<body>
    <div class="tag">{{ mb_strtoupper(__('announcements.notice.tag')) }}</div>
    <h1>{{ $announcement->title }}</h1>
    <div class="where">{{ $announcement->building?->name ?? $tenant->name }}@if($announcement->entrance) · {{ __('announcements.entrance', ['name' => $announcement->entrance->name]) }}@endif</div>
    <div class="body">{{ $announcement->body }}</div>
    <div class="foot">{{ ($announcement->publish_at ?? $announcement->created_at)->format('d.m.Y') }}<br>{{ $tenant->legal_name ?: $tenant->name }}@if($line = \App\Domain\Compliance\ManagerRegistration::line($tenant))<br>{{ $line }}@endif</div>
</body></html>
