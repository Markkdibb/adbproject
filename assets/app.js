/*
 * Solid Waste Management System
 * - Shows the truck loader when the person leaves a page or submits a form.
 * - Show/hide password buttons.
 * The first-load animation is handled by the inline script in includes/loader.php.
 */
(function () {
    "use strict";

    var loader = document.getElementById("pageLoader");
    var loaderText = document.getElementById("loaderText");
    var loaderFill = document.getElementById("loaderFill");
    var safetyTimer = null;

    var sidebar = document.querySelector(".sidebar");
    if (sidebar) {
        var app = sidebar.closest(".app");
        var sidebarToggle = app ? app.querySelector(".sidebar-toggle") : null;
        var sidebarBackdrop = app ? app.querySelector(".sidebar-backdrop") : null;
        if (app && sidebarToggle && sidebarBackdrop) {
            app.classList.add("has-sidebar-drawer");
            sidebarToggle.hidden = false;
            sidebar.setAttribute("aria-hidden", "true");
            sidebar.inert = true;

            function setSidebarOpen(open) {
                app.classList.toggle("sidebar-open", open);
                sidebarToggle.setAttribute("aria-expanded", open ? "true" : "false");
                sidebarToggle.setAttribute("aria-label", open ? "Close navigation" : "Open navigation");
                sidebarBackdrop.hidden = !open;
                sidebar.setAttribute("aria-hidden", open ? "false" : "true");
                sidebar.inert = !open;
            }

            sidebarToggle.addEventListener("click", function () {
                setSidebarOpen(sidebarToggle.getAttribute("aria-expanded") !== "true");
            });
            sidebarBackdrop.addEventListener("click", function () {
                setSidebarOpen(false);
                sidebarToggle.focus();
            });
            document.addEventListener("keydown", function (event) {
                if (event.key === "Escape" && app.classList.contains("sidebar-open")) {
                    setSidebarOpen(false);
                    sidebarToggle.focus();
                }
            });
        }
    }

    // Start the loader from empty and let the truck drive.
    function showLoader(text) {
        if (!loader) { return; }

        try { sessionStorage.setItem("swmsNav", "1"); } catch (err) {}

        if (loaderText && text) { loaderText.textContent = text; }

        loader.classList.remove("is-complete", "is-resume", "is-running");

        if (loaderFill) {
            loaderFill.style.transition = "none";
            void loaderFill.offsetWidth;
            loaderFill.style.transition = "";
        }

        loader.classList.remove("is-done");

        requestAnimationFrame(function () {
            loader.classList.add("is-running");
        });

        // If the browser never leaves the page (a download, or the person
        // pressed Esc), do not leave the screen covered.
        clearTimeout(safetyTimer);
        safetyTimer = setTimeout(hideLoader, 12000);
    }

    function hideLoader() {
        if (!loader) { return; }

        try { sessionStorage.removeItem("swmsNav"); } catch (err) {}

        loader.classList.add("is-done");
    }

    // Links to other pages of this site.
    document.addEventListener("click", function (event) {
        if (event.defaultPrevented || event.button !== 0) { return; }
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) { return; }

        var link = event.target.closest("a[href]");
        if (!link) { return; }
        if (link.target && link.target !== "_self") { return; }
        if (link.hasAttribute("download")) { return; }

        var url;
        try { url = new URL(link.href, window.location.href); } catch (err) { return; }

        if (url.origin !== window.location.origin) { return; }
        if (url.protocol !== "http:" && url.protocol !== "https:") { return; }

        // Same page, only the #anchor changes.
        if (url.pathname === window.location.pathname &&
            url.search === window.location.search && url.hash) { return; }

        showLoader(link.getAttribute("data-loading-text") || "Loading…");
    });

    // Form submissions (after built-in validation and any confirm() dialog).
    document.addEventListener("submit", function (event) {
        if (event.defaultPrevented) { return; }

        var form = event.target;
        if (!form || form.hasAttribute("data-no-loader")) { return; }

        // Do not disable the button: its name/value must still be submitted.
        if (event.submitter) { event.submitter.classList.add("is-loading"); }

        showLoader(form.getAttribute("data-loading-text") || "Saving…");
    });

    // Back/forward button restores the page from cache with the loader open.
    window.addEventListener("pageshow", function (event) {
        if (event.persisted) { hideLoader(); }
    });

    // Show/hide password.
    document.querySelectorAll("[data-toggle-password]").forEach(function (button) {
        button.addEventListener("click", function () {
            var input = document.getElementById(button.getAttribute("data-toggle-password"));
            if (!input) { return; }

            var show = input.type === "password";
            input.type = show ? "text" : "password";
            button.textContent = show ? "Hide" : "Show";
            button.setAttribute("aria-pressed", show ? "true" : "false");
        });
    });
})();
