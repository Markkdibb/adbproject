<?php
// Truck loading bar. Include directly after <body>.
// Set $loaderHidden = true before including to start hidden (login page).
$loaderHidden = $loaderHidden ?? false;
?>
<noscript><style>.page-loader { display: none !important; }</style></noscript>

<div class="page-loader<?= $loaderHidden ? " is-done" : "" ?>" id="pageLoader" role="status" aria-live="polite">
    <div class="loader-inner">
        <div class="loader-track">
            <div class="loader-fill" id="loaderFill">
                <div class="loader-truck">
                    <?php include __DIR__ . "/truck.php"; ?>
                </div>
            </div>
        </div>
        <p class="loader-text" id="loaderText">Loading…</p>
    </div>
</div>

<script>
    // Finishes the first-load animation. Kept inline so the loader can never
    // get stuck, even if assets/app.js fails to load.
    (function () {
        var loader = document.getElementById("pageLoader");
        if (!loader) { return; }

        var resumed = false;
        try {
            if (sessionStorage.getItem("swmsNav")) {
                resumed = true;
                sessionStorage.removeItem("swmsNav");
            }
        } catch (err) {}

        if (!loader.classList.contains("is-done")) {
            if (resumed) {
                loader.classList.add("is-resume");
            } else {
                requestAnimationFrame(function () {
                    requestAnimationFrame(function () {
                        loader.classList.add("is-running");
                    });
                });
            }
        }

        var started = Date.now();
        var minimum = resumed ? 120 : 400;

        function finish() {
            var wait = Math.max(0, minimum - (Date.now() - started));
            setTimeout(function () {
                loader.classList.add("is-complete");
                setTimeout(function () { loader.classList.add("is-done"); }, 260);
            }, wait);
        }

        if (loader.classList.contains("is-done")) { return; }

        if (document.readyState === "complete") {
            finish();
        } else {
            window.addEventListener("load", finish);
        }
    })();
</script>
