/*
 * Shops page (platform administrator): opens the "Register shop" form and sends it to the server.
 */

const registerShopForm = document.getElementById("register-shop-form");

function todayAsInputValue() {
  return new Date().toISOString().slice(0, 10);
}

function oneYearFromToday() {
  const date = new Date();
  date.setFullYear(date.getFullYear() + 1);
  return date.toISOString().slice(0, 10);
}

function openRegisterShopDialog() {
  registerShopForm.reset();
  registerShopForm.elements.start_date.value = todayAsInputValue();
  registerShopForm.elements.end_date.value = oneYearFromToday();
  openDialog("register-shop-dialog");
}

registerShopForm.addEventListener("submit", function (event) {
  event.preventDefault();
  submitForm(registerShopForm, "/api/admin/register-shop.php", {}, function (data) {
    document.getElementById("register-shop-dialog").close();
    showActivationResult(data.development_activation_link);
  });
});

document.querySelectorAll("[data-action='open-register-shop']").forEach(function (button) {
  button.addEventListener("click", openRegisterShopDialog);
});
