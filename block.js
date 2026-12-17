"use strict";

wp.blocks.registerBlockType("wpts/schulungen", {
    apiVersion: 3,
    title: "Schulungstermine",
    category: "widgets",
    icon: "calendar-alt",
    description: "Zeigt die veröffentlichten Schulungen mit ihrer aktuellen Belegung und Online-Anmeldung.",
    supports: { html: false },
    edit() {
        const props = wp.blockEditor.useBlockProps();
        return wp.element.createElement("div", props,
            wp.element.createElement("strong", null, "Schulungstermine"),
            wp.element.createElement("p", null, "Hier werden auf der Website die kommenden Schulungen angezeigt.")
        );
    },
    save() {
        return null;
    },
});
