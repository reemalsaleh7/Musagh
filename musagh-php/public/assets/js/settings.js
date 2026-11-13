/*
 * Settings page: fills the pricing form with the saved values and sends changes to the server.
 */

const pricingForm = document.getElementById("pricing-form");

/** The making value label shows the unit of the chosen basis. */
function updateMakingValueLabel() {
  const labels = {
    per_gram: ["القيمة (د.ب لكل غرام)", "Value (BHD per gram)"],
    per_item: ["القيمة (د.ب للقطعة)", "Value (BHD per item)"],
    percent_gold: ["القيمة (% من قيمة الذهب)", "Value (% of gold value)"],
  };
  const label = pricingForm.querySelector("label[for='field-making_value']");
  const [arabic, english] = labels[pricingForm.elements.making_basis.value];
  label.dataset.ar = arabic;
  label.dataset.en = english;
  label.textContent = tx(arabic, english);
}

fillForm(pricingForm, JSON.parse(pricingForm.dataset.values));
updateMakingValueLabel();

pricingForm.elements.making_basis.addEventListener("change", updateMakingValueLabel);
pricingForm.addEventListener("submit", function (event) {
  event.preventDefault();
  submitForm(pricingForm, "/api/settings/save-pricing.php", {}, function () {
    window.location.reload();   // Shows the updated example price
  });
});
