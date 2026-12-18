"use strict";

document.querySelectorAll(".wpts-image-link[data-open-booking]").forEach((link) => {
    link.addEventListener("click", (event) => {
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const booking = document.getElementById(link.hash.slice(1));
        if (!booking) return;
        event.preventDefault();
        booking.open = true;
        booking.querySelector("summary").focus();
    });
});

document.querySelectorAll(".wpts-booking").forEach((booking) => {
    const form = booking.querySelector("form");
    const fields = form.querySelector(".wpts-participants");
    const add = form.querySelector(".wpts-add");
    const submit = form.querySelector(".wpts-submit");
    const captcha = form.querySelector(".wpts-captcha");
    const message = booking.querySelector(".wpts-message");
    const max = Math.min(50, Number(form.dataset.free));
    let widget;
    let captchaReady = false;
    let submitting = false;

    function update() {
        [...fields.children].forEach((person, index) => {
            person.querySelector("legend").textContent = `Teilnehmer/in ${index + 1}`;
            person.querySelector(".wpts-remove").hidden = fields.children.length === 1;
            person.querySelectorAll("[data-field]").forEach((input) => {
                input.name = `people[${index}][${input.dataset.field}]`;
            });
        });
        add.disabled = fields.children.length >= max;
        submit.disabled = submitting || !captchaReady;
    }

    function addPerson() {
        const person = form.querySelector("template").content.firstElementChild.cloneNode(true);
        person.querySelector(".wpts-remove").addEventListener("click", () => {
            person.remove();
            update();
            add.focus();
        });
        fields.append(person);
        update();
        return person.querySelector("input");
    }

    function captchaStatus(ready, text) {
        captchaReady = ready;
        update();
        if (text) message.textContent = text;
    }

    addPerson();
    add.addEventListener("click", () => addPerson().focus());
    booking.addEventListener("toggle", () => {
        if (!booking.open || widget !== undefined) return;
        if (!window.turnstile) {
            message.textContent = "Der Bot-Schutz konnte nicht geladen werden. Bitte laden Sie die Seite neu.";
            return;
        }
        window.turnstile.ready(() => {
            widget = window.turnstile.render(captcha, {
                sitekey: captcha.dataset.sitekey,
                action: "wpts_schulung_buchen",
                language: "de",
                size: "flexible",
                callback: () => captchaStatus(true),
                "expired-callback": () => captchaStatus(false, "Die Sicherheitsprüfung ist abgelaufen. Bitte wiederholen Sie sie."),
                "error-callback": () => captchaStatus(false, "Die Sicherheitsprüfung ist fehlgeschlagen."),
            });
        });
    });

    form.addEventListener("submit", async (event) => {
        event.preventDefault();
        if (submitting || !captchaReady) return;
        submitting = true;
        message.textContent = "Die Anmeldung wird geprüft …";
        update();
        try {
            const response = await fetch(form.getAttribute("action"), {
                method: "POST",
                body: new FormData(form),
                credentials: "same-origin",
            });
            const result = await response.json();
            message.textContent = result.data?.message || "Die Antwort konnte nicht verarbeitet werden.";
            if (result.success) {
                const article = booking.closest(".wpts-course");
                article.querySelector(".wpts-occupancy").textContent = `${result.data.booked} von ${result.data.capacity} Plätzen belegt`;
                article.querySelector("progress").value = result.data.booked;
                booking.querySelector("summary").textContent = "Anmeldung gespeichert";
                form.hidden = true;
                fields.replaceChildren();
            }
        } catch {
            message.textContent = "Der Server hat die Anmeldung nicht bestätigt. Bitte prüfen Sie zuerst, ob Sie eine Bestätigung per E-Mail erhalten haben.";
        } finally {
            submitting = false;
            captchaReady = false;
            update();
            if (!form.hidden && widget !== undefined) window.turnstile.reset(widget);
        }
    });
});
