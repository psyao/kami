{{-- The Slideshow Block: its images in the order the editor gave them. --}}
<ul class="slideshow">
    @foreach ($slides as $slide)
        <li><x-kami::image :media="$slide" preset="card" /></li>
    @endforeach
</ul>
