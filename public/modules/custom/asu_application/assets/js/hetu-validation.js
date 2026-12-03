(function (Drupal, once) {
  const PATTERN = /^(\d{2})(\d{2})(\d{2})([-+YXWVUABCDEF])(\d{3})([0-9A-Z])$/;
  const CHECK_CHARS = "0123456789ABCDEFHJKLMNPRSTUVWXY";
  const MAIN_SELECTOR = 'input[name="main_applicant[0][national_identification_number]"]';
  const ADDITIONAL_SELECTOR = 'input[name="applicant[0][national_identification_number]"]';
  const HAS_ADDITIONAL_SELECTOR = 'input[name="applicant[0][has_additional_applicant]"]';

  /**
   * Returns the century base year for a HETU century marker.
   */
  function centuryFor(marker) {
    if (marker === "+") {
      return 1800;
    }
    return "ABCDEF".indexOf(marker) !== -1 ? 2000 : 1900;
  }

  /**
   * Validates a HETU; returns null, "format" or "checksum".
   */
  function validateHetu(rawValue) {
    const value = String(rawValue || "").trim().toUpperCase();
    const match = PATTERN.exec(value);
    // Individual numbers 000 and 001 are not issued.
    if (!match || parseInt(match[5], 10) < 2) {
      return "format";
    }

    const day = parseInt(match[1], 10);
    const month = parseInt(match[2], 10);
    const year = centuryFor(match[4]) + parseInt(match[3], 10);
    const date = new Date(Date.UTC(year, month - 1, day));
    if (
      date.getUTCFullYear() !== year ||
      date.getUTCMonth() !== month - 1 ||
      date.getUTCDate() !== day
    ) {
      return "format";
    }

    const number = parseInt(match[1] + match[2] + match[3] + match[5], 10);
    if (CHECK_CHARS[number % 31] !== match[6]) {
      return "checksum";
    }
    return null;
  }

  /**
   * Returns the translated message for an error code.
   */
  function messageFor(error) {
    if (error === "checksum") {
      return Drupal.t("The check character of the personal identity code does not match. Check the personal identity code.");
    }
    return Drupal.t("The personal identity code is in the wrong format. Enter the whole personal identity code, for example 131052-308T.");
  }

  /**
   * Returns the error element id for an input.
   */
  function errorIdFor(input) {
    return (input.id || input.name) + "--hetu-error";
  }

  /**
   * Removes an id from the input's aria-describedby list.
   */
  function removeDescribedBy(input, id) {
    const ids = (input.getAttribute("aria-describedby") || "")
      .split(/\s+/)
      .filter(function (item) {
        return item && item !== id;
      });
    if (ids.length) {
      input.setAttribute("aria-describedby", ids.join(" "));
    }
    else {
      input.removeAttribute("aria-describedby");
    }
  }

  /**
   * Clears the HETU error state from an input.
   */
  function clearError(input) {
    const id = errorIdFor(input);
    const existing = document.getElementById(id);
    if (existing) {
      existing.remove();
    }
    input.removeAttribute("aria-invalid");
    input.classList.remove("error");
    removeDescribedBy(input, id);
  }

  /**
   * Shows a HETU error message for an input.
   */
  function showError(input, error) {
    const id = errorIdFor(input);
    let message = document.getElementById(id);
    if (!message) {
      message = document.createElement("div");
      message.id = id;
      message.className = "hds-text-input__error-text hetu-error";
      message.setAttribute("role", "alert");
      (input.closest(".js-form-item") || input.parentNode).appendChild(message);
    }
    message.textContent = messageFor(error);
    input.setAttribute("aria-invalid", "true");
    input.classList.add("error");
    removeDescribedBy(input, id);
    input.setAttribute(
      "aria-describedby",
      ((input.getAttribute("aria-describedby") || "") + " " + id).trim(),
    );
  }

  /**
   * Validates an input and updates its error state; returns true when valid.
   */
  function checkInput(input) {
    // Empty values are handled by the required attribute and server side.
    if (String(input.value || "").trim() === "") {
      clearError(input);
      return true;
    }
    const error = validateHetu(input.value);
    if (error) {
      showError(input, error);
      return false;
    }
    clearError(input);
    return true;
  }

  /**
   * Returns the HETU inputs that must be valid before final submit.
   */
  function inputsToValidate(form) {
    const inputs = [];
    const main = form.querySelector(MAIN_SELECTOR);
    if (main) {
      inputs.push(main);
    }
    const hasAdditional = form.querySelector(HAS_ADDITIONAL_SELECTOR);
    const additional = form.querySelector(ADDITIONAL_SELECTOR);
    if (additional && hasAdditional && hasAdditional.checked) {
      inputs.push(additional);
    }
    return inputs;
  }

  /**
   * Blocks the event when any required HETU input is invalid.
   */
  function guardSubmit(form, event) {
    const invalid = inputsToValidate(form).filter(function (input) {
      return !checkInput(input);
    });
    if (invalid.length) {
      event.preventDefault();
      event.stopImmediatePropagation();
      invalid[0].focus();
    }
  }

  /**
   * Returns true when the element is the final submit button.
   */
  function isFinalSubmit(element) {
    return Boolean(element && element.name === "submit-application");
  }

  Drupal.behaviors.asuHetuValidation = {
    attach: function (context) {
      once("asu-hetu-input", MAIN_SELECTOR + ", " + ADDITIONAL_SELECTOR, context)
        .forEach(function (input) {
          input.addEventListener("blur", function () {
            checkInput(input);
          });
          input.addEventListener("input", function () {
            if (input.getAttribute("aria-invalid") === "true") {
              checkInput(input);
            }
          });

          const form = input.form;
          if (!form || form.dataset.hetuGuard) {
            return;
          }
          form.dataset.hetuGuard = "1";
          // Capture phase runs before button handlers such as the
          // replace-application confirm dialog in application-submit.js.
          form.addEventListener("click", function (event) {
            const button = event.target.closest && event.target.closest("button, input");
            if (isFinalSubmit(button)) {
              guardSubmit(form, event);
            }
          }, true);
          form.addEventListener("submit", function (event) {
            if (isFinalSubmit(event.submitter)) {
              guardSubmit(form, event);
            }
          }, true);
        });
    },
  };
})(Drupal, once);
