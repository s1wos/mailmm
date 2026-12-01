<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
@foreach (config('public_pages') as $page)
    <url><loc>{{ $siteUrl.$page['path'] }}</loc></url>
@endforeach
</urlset>
