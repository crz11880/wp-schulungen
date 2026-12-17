"use strict";

document.querySelectorAll("#wpts-delivery").forEach((delivery) => {
    const groups = new Map([
        ["online", document.querySelector("#wpts-online-fields")],
        ["onsite", document.querySelector("#wpts-onsite-fields")],
    ]);

    function updateVenueFields() {
        for (const [option, group] of groups) {
            const visible = delivery.value === option;
            group.hidden = !visible;
            group.querySelectorAll("input, textarea").forEach((input) => {
                input.disabled = !visible;
                input.required = visible;
            });
        }
    }

    delivery.addEventListener("change", updateVenueFields);
    updateVenueFields();
});
