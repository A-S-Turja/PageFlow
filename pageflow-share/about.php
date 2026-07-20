<?php

declare(strict_types=1);
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>About PageFlow</title></head>
<body>
<section class="pf-home-hero" style="grid-template-columns:minmax(0,1fr) minmax(260px,.65fr);" aria-labelledby="about-title">
    <div>
        <p class="pf-eyebrow">About PageFlow</p>
        <h1 id="about-title">A calmer way to move through your library.</h1>
        <p class="pf-lead">PageFlow began as PageFlow, a database-management project built around real library tasks. It now brings discovery, borrowing, branch activity, messages, and administration into one clearer experience.</p>
        <div class="pf-hero-actions">
            <a class="pf-button pf-button-primary" href="books.php">Browse the collection</a>
            <a class="pf-button pf-button-ghost" href="contact.php">Visit a branch</a>
        </div>
    </div>
    <div class="pf-hero-art" aria-hidden="true"><div class="pf-book-stack"><span></span><span></span><span></span></div></div>
</section>

<section class="pf-section" aria-labelledby="principles-title">
    <div class="pf-section-heading"><div><p class="pf-eyebrow">Design principles</p><h2 id="principles-title">Useful first. Beautiful by restraint.</h2><p>Every PageFlow screen is designed to help readers and staff complete a real task without unnecessary noise.</p></div></div>
    <div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:1rem;">
        <article class="card"><span class="badge">01</span><h3>Clear</h3><p>Consistent navigation, understandable forms, and focused dashboards make the next action obvious.</p></article>
        <article class="card"><span class="badge">02</span><h3>Inclusive</h3><p>Keyboard access, visible focus, readable contrast, responsive layouts, and reduced motion support are part of the foundation.</p></article>
        <article class="card"><span class="badge">03</span><h3>Practical</h3><p>PageFlow preserves the strongest library workflows while improving their security, reliability, and everyday usefulness.</p></article>
    </div>
</section>

<section class="pf-section" aria-labelledby="team-title">
    <div class="pf-section-heading"><div><p class="pf-eyebrow">Project team</p><h2 id="team-title">The people behind the original project</h2><p>PageFlow builds on the work created by CSEDU students at the University of Dhaka.</p></div></div>
    <div style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:1rem;">
        <article class="card" style="display:grid;grid-template-columns:110px minmax(0,1fr);gap:1.25rem;align-items:start;">
            <img src="assets/about/jubair.jpg" alt="Jubair Ahammad Akter" style="width:110px;height:110px;object-fit:cover;border-radius:1rem;">
            <div><p class="pf-eyebrow">Developer</p><h3 style="margin:.25rem 0;">Jubair Ahammad Akter</h3><p>CSEDU, University of Dhaka. Competitive programmer and software developer with interests in algorithms, data structures, and open-source development.</p><a href="https://github.com/Jubair-Adib" target="_blank">GitHub profile</a></div>
        </article>
        <article class="card" style="display:grid;grid-template-columns:110px minmax(0,1fr);gap:1.25rem;align-items:start;">
            <img src="assets/about/ariful.jpg" alt="Ariful Islam" style="width:110px;height:110px;object-fit:cover;border-radius:1rem;">
            <div><p class="pf-eyebrow">Developer</p><h3 style="margin:.25rem 0;">Ariful Islam</h3><p>CSEDU, University of Dhaka. A collaborative problem solver who contributed to the project’s design, development, and database work.</p></div>
        </article>
    </div>
</section>
</body>
</html>
