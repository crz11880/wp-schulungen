"use strict";

document.querySelector("#wpts-select-image")?.addEventListener("click", () => {
    const frame = wp.media({
        title: "Schulungsbild auswählen",
        button: { text: "Bild übernehmen" },
        library: { type: "image" },
        multiple: false,
    });
    frame.on("select", () => {
        const image = frame.state().get("selection").first().toJSON();
        document.querySelector("#wpts-image-id").value = image.id;
        const preview = document.createElement("img");
        preview.src = image.sizes?.thumbnail?.url || image.url;
        preview.alt = image.alt || "";
        preview.width = 120;
        document.querySelector("#wpts-image-preview").replaceChildren(preview);
    });
    frame.open();
});
