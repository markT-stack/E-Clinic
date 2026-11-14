(function () {
  function bindPasswordStrength(inputId, guidanceId) {
    const input = document.getElementById(inputId);
    const guidance = document.getElementById(guidanceId);
    if (!input || !guidance) return;

    const countLabel = guidance.querySelector("[data-password-count]");
    const strengthLabel = guidance.querySelector("[data-password-strength]");
    const meter = guidance.querySelector('[role="meter"]');
    const meterFill = meter?.querySelector("span");

    function update() {
      const password = input.value;
      const characters = Array.from(password).length;
      const bytes = new TextEncoder().encode(password).length;
      let strength = 0;
      let label = "Enter a password";

      if (password.length > 0) {
        if (characters < 8) {
          label = "Too short";
        } else {
          strength = 1;
          if (characters >= 12) strength++;
          if (/[a-z]/.test(password) && /[A-Z]/.test(password)) strength++;
          if (/\d/.test(password)) strength++;
          if (/[^A-Za-z0-9]/.test(password)) strength++;
          strength = Math.min(strength, 4);
          label = ["", "Weak", "Fair", "Good", "Strong"][strength];
        }
      }

      if (bytes > 72) {
        strength = 0;
        label = "Too long";
      }

      if (countLabel) {
        countLabel.textContent = `${characters} / 8 characters (minimum 8)${bytes > 72 ? " · exceeds the 72-byte limit" : ""}`;
      }
      if (strengthLabel) strengthLabel.textContent = label;
      if (meter) {
        meter.setAttribute("aria-valuenow", String(strength));
        meter.setAttribute("aria-valuetext", label);
        meter.dataset.strength = strength === 0 ? "weak" : ["", "weak", "fair", "good", "strong"][strength];
      }
      if (meterFill) meterFill.style.width = `${strength * 25}%`;
      guidance.dataset.strength = strength === 0 ? (password.length === 0 ? "empty" : "weak") : ["", "weak", "fair", "good", "strong"][strength];
    }

    input.addEventListener("input", update);
    update();
  }

  function bindPasswordMatch(passwordId, confirmationId, statusId) {
    const password = document.getElementById(passwordId);
    const confirmation = document.getElementById(confirmationId);
    const status = document.getElementById(statusId);
    if (!password || !confirmation || !status) return;

    function update() {
      if (!confirmation.value) {
        status.textContent = "Re-enter your password to confirm it.";
        status.classList.remove("is-match", "is-mismatch");
        return;
      }

      const matches = password.value === confirmation.value;
      status.textContent = matches ? "Passwords match." : "Passwords do not match.";
      status.classList.toggle("is-match", matches);
      status.classList.toggle("is-mismatch", !matches);
    }

    password.addEventListener("input", update);
    confirmation.addEventListener("input", update);
    update();
  }

  window.bindPasswordStrength = bindPasswordStrength;
  window.bindPasswordMatch = bindPasswordMatch;
})();
