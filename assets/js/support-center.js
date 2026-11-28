(function () {
  function config() {
    return window.YoOhwSupportPortalConfig || window.YoOhwSupportConfig || { maxFiles: 5, maxSize: 5242880, messages: {} };
  }

  function message(key, fallback) {
    return (config().messages && config().messages[key]) || fallback;
  }

  function setupNavigation() {
    var toggle = document.querySelector(".yoohw-nav-toggle");
    var nav = document.getElementById("yoohw-support-nav");
    var skipLink = document.querySelector(".yoohw-skip-link");

    if (!toggle || !nav) return;

    toggle.addEventListener("click", function () {
      var isOpen = toggle.getAttribute("aria-expanded") === "true";
      toggle.setAttribute("aria-expanded", isOpen ? "false" : "true");
      nav.classList.toggle("is-open", !isOpen);
    });

    if (skipLink) {
      skipLink.addEventListener("click", function () {
        toggle.setAttribute("aria-expanded", "false");
        nav.classList.remove("is-open");
      });
    }
  }

  function setupBrandIcon() {
    var image = document.querySelector(".yoohw-brand-icon");

    if (!image) return;

    function hideUnavailableIcon() {
      var mark = image.closest(".yoohw-brand-mark");
      if (mark) mark.remove();
    }

    image.addEventListener("error", hideUnavailableIcon, { once: true });
    if (image.complete && image.naturalWidth === 0) hideUnavailableIcon();
  }

  function setupPasswordToggles() {
    document.querySelectorAll(".yoohw-password-toggle").forEach(function (button) {
      button.addEventListener("click", function () {
        var field = button.closest(".yoohw-password-field");
        var input = field ? field.querySelector("input") : null;
        var iconOn = button.querySelector("[data-icon-on]");
        var iconOff = button.querySelector("[data-icon-off]");

        if (!input) return;

        var show = input.type === "password";
        input.type = show ? "text" : "password";
        button.setAttribute("aria-label", show ? button.dataset.hideLabel : button.dataset.showLabel);

        if (iconOn) iconOn.hidden = show;
        if (iconOff) iconOff.hidden = !show;
      });
    });
  }

  function passwordStrengthLabels() {
    var wpLabels = window.pwsL10n || {};

    return {
      empty: message("passwordStrengthEmpty", wpLabels.empty || "Password strength"),
      short: message("passwordStrengthShort", wpLabels.short || "Very weak"),
      bad: message("passwordStrengthBad", wpLabels.bad || "Weak"),
      good: message("passwordStrengthGood", wpLabels.good || "Medium"),
      strong: message("passwordStrengthStrong", wpLabels.strong || "Strong"),
      mismatch: message("passwordStrengthMismatch", wpLabels.mismatch || "Mismatch")
    };
  }

  function passwordStrengthScore(password, input) {
    if (window.wp && window.wp.passwordStrength && window.wp.passwordStrength.meter) {
      var disallowed = [];

      if (window.wp.passwordStrength.userInputDisallowedList) {
        disallowed = window.wp.passwordStrength.userInputDisallowedList();
      }

      if (!Array.isArray(disallowed)) {
        disallowed = [];
      }

      if (input && input.dataset.userInput) {
        disallowed.push(input.dataset.userInput);
      }

      return window.wp.passwordStrength.meter(password, disallowed, "");
    }

    if (password.length >= 14) return 4;
    if (password.length >= 10) return 3;
    if (password.length >= 7) return 2;

    return 1;
  }

  function setupPasswordStrength() {
    document.querySelectorAll("[data-yoohw-password-strength]").forEach(function (input) {
      var form = input.closest("form");
      var result = form ? form.querySelector("[data-yoohw-password-strength-result]") : document.querySelector("[data-yoohw-password-strength-result]");
      var labels = passwordStrengthLabels();

      if (!result) return;

      function update() {
        var value = input.value || "";
        var className = "short";
        var label = labels.short;
        var score;

        if (!value) {
          result.className = "yoohw-password-strength is-empty";
          result.textContent = labels.empty;
          return;
        }

        score = passwordStrengthScore(value, input);

        if (score === 5) {
          className = "mismatch";
          label = labels.mismatch;
        } else if (score === 4) {
          className = "strong";
          label = labels.strong;
        } else if (score === 3) {
          className = "good";
          label = labels.good;
        } else if (score === 2) {
          className = "bad";
          label = labels.bad;
        }

        result.className = "yoohw-password-strength " + className;
        result.textContent = label;
      }

      input.addEventListener("input", update);
      input.addEventListener("keyup", update);
      input.addEventListener("change", update);
      update();
    });
  }

  function lockSubmit(form) {
    if (!form || form.dataset.yoohwSubmitting === "1") return false;

    form.dataset.yoohwSubmitting = "1";

    if (window.tinymce) {
      window.tinymce.triggerSave();
    }

    var submit = form.querySelector('button[type="submit"], input[type="submit"]');

    if (submit) {
      if ("value" in submit) {
        submit.value = message("submitting", "Submitting. Please wait...");
      } else {
        submit.textContent = message("submitting", "Submitting. Please wait...");
      }

      submit.disabled = true;
      submit.style.pointerEvents = "none";
      submit.style.opacity = "0.65";
    }

    return true;
  }

  function setupSubmitLocks() {
    document.querySelectorAll(".yoohw-support form[data-yoohw-form], .yoohw-support form#commentform").forEach(function (form) {
      if (form.id === "commentform") {
        form.noValidate = true;
        form.setAttribute("enctype", "multipart/form-data");
      }

      form.addEventListener("submit", function (event) {
        if (!lockSubmit(form)) {
          event.preventDefault();
        }
      });
    });
  }

  function enhanceCodeBlocks(root) {
    if (!root) return;

    root.querySelectorAll("pre").forEach(function (pre) {
      if (pre.closest(".yoohw-codeblock")) return;

      var wrapper = document.createElement("div");
      wrapper.className = "yoohw-codeblock";
      pre.parentNode.insertBefore(wrapper, pre);
      wrapper.appendChild(pre);
      pre.tabIndex = 0;

      var toolbar = document.createElement("div");
      toolbar.className = "yoohw-codeblock-toolbar";

      var label = document.createElement("span");
      label.className = "yoohw-codeblock-label";
      label.textContent = "code";

      var copyButton = document.createElement("button");
      copyButton.type = "button";
      copyButton.className = "yoohw-codeblock-button";
      copyButton.textContent = message("copy", "Copy");

      copyButton.addEventListener("click", function () {
        var text = pre.innerText || pre.textContent || "";

        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(text).then(function () {
            copyButton.textContent = message("copied", "Copied");
            window.setTimeout(function () {
              copyButton.textContent = message("copy", "Copy");
            }, 1200);
          });
          return;
        }

        var selection = window.getSelection();
        var range = document.createRange();
        range.selectNodeContents(pre);
        selection.removeAllRanges();
        selection.addRange(range);
      });

      toolbar.appendChild(label);
      toolbar.appendChild(copyButton);
      wrapper.insertBefore(toolbar, pre);
    });
  }

  function setupCodeBlocks() {
    document.querySelectorAll(".yoohw-topic-body, .yoohw-reply-content").forEach(enhanceCodeBlocks);
  }

  function setupDateTimes() {
    if (!config().dateTime || config().dateTime.mode !== "browser" || !window.Intl || !window.Intl.DateTimeFormat) return;
    try {
      var dateFormat = new Intl.DateTimeFormat(undefined, { year: "numeric", month: "short", day: "numeric" });
      var timeFormat = new Intl.DateTimeFormat(undefined, { year: "numeric", month: "short", day: "numeric", hour: "numeric", minute: "2-digit" });
      var fullFormat = new Intl.DateTimeFormat(undefined, { weekday: "long", year: "numeric", month: "long", day: "numeric", hour: "numeric", minute: "2-digit", second: "2-digit" });
      var timezone = dateFormat.resolvedOptions().timeZone;
      if (!timezone) return;
      function offsetLabel(date) {
        var offset = -date.getTimezoneOffset();
        return "UTC" + (offset < 0 ? "−" : "+") + String(Math.floor(Math.abs(offset) / 60)).padStart(2, "0") + ":" + String(Math.abs(offset) % 60).padStart(2, "0");
      }
      var converted = 0;
      document.querySelectorAll("time[data-yoohw-date]").forEach(function (element) {
        var raw = element.getAttribute("datetime");
        if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/.test(raw || "")) return;
        var date = new Date(raw);
        if (!Number.isFinite(date.getTime()) || date.toISOString() !== raw.replace("Z", ".000Z")) return;
        var text = (element.dataset.yoohwDate === "datetime" ? timeFormat : dateFormat).format(date);
        var full = fullFormat.format(date) + " · " + timezone + " (" + offsetLabel(date) + ")";
        element.textContent = text;
        element.setAttribute("data-yoohw-full-date", full);
        element.setAttribute("aria-label", full);
        element.tabIndex = 0;
        function restoreTooltip() { element.removeAttribute("data-yoohw-tooltip-dismissed"); }
        element.addEventListener("focus", restoreTooltip);
        element.addEventListener("mouseenter", restoreTooltip);
        converted++;
      });
      if (converted) {
        // Escape must also dismiss hover-only details when focus is elsewhere.
        document.addEventListener("keydown", function (event) {
          if (event.key === "Escape") {
            document.querySelectorAll("time[data-yoohw-full-date]").forEach(function (element) {
              element.setAttribute("data-yoohw-tooltip-dismissed", "");
            });
          }
        });
        var label = timezone + " (" + offsetLabel(new Date()) + ")";
        document.querySelectorAll("[data-yoohw-timezone]").forEach(function (element) {
          element.textContent = message("timesShownIn", "Times shown in %s").replace("%s", label);
          element.hidden = false;
        });
      }
    } catch (error) {
      // Keep the server-rendered site format if browser internationalization is unavailable.
    }
  }

  function setupReplyAvatars() {
    document.querySelectorAll(".yoohw-reply-avatar").forEach(function (image) {
      var initial = image.closest(".yoohw-avatar").querySelector(".yoohw-avatar-initial");
      function showAvatar() {
        if (initial) initial.hidden = true;
      }
      function showInitial() {
        if (initial) initial.hidden = false;
        image.remove();
      }
      image.addEventListener("load", showAvatar, { once: true });
      image.addEventListener("error", showInitial, { once: true });
      if (image.complete) {
        if (image.naturalWidth > 0) showAvatar();
        else showInitial();
      }
    });
  }

  function setupReplyHistory() {
    document.querySelectorAll(".yoohw-replies").forEach(function (section) {
      var list = section.querySelector(".yoohw-reply-list");
      var history = section.querySelector(".yoohw-reply-history");
      var button = history ? history.querySelector("button") : null;
      if (!list || !button) return;
      var count = history.querySelector("[data-reply-history-count]");
      var progress = history.querySelector("[data-reply-history-progress]");
      var label = history.querySelector("[data-reply-history-label]");
      var status = section.querySelector("[data-reply-history-status]");

      var replies = Array.prototype.slice.call(list.children);
      var historyConfig = config().conversation || {};
      var batchSize = Math.max(1, Math.min(100, parseInt(historyConfig.replyBatchSize, 10) || 5));
      var firstVisible = historyConfig.collapseReplies === false ? 0 : Math.max(0, replies.length - batchSize);

      function update() {
        replies.forEach(function (reply, index) { reply.hidden = index < firstVisible; });
        history.hidden = firstVisible === 0;
        var nextCount = Math.min(batchSize, firstVisible);
        count.textContent = message(firstVisible === 1 ? "olderReply" : "olderReplies", firstVisible === 1 ? "%d older reply available" : "%d older replies available").replace("%d", firstVisible);
        progress.textContent = message("replyProgress", "Showing %1$d of %2$d replies").replace("%1$d", replies.length - firstVisible).replace("%2$d", replies.length);
        label.textContent = message(nextCount === 1 ? "showOlderReply" : "showOlderReplies", nextCount === 1 ? "Show %d older reply" : "Show %d older replies").replace("%d", nextCount);
      }

      function revealLinkedReply() {
        var id;
        try { id = decodeURIComponent(window.location.hash.slice(1)); } catch (error) { return; }
        var index = replies.findIndex(function (reply) { return reply.id === id; });
        if (index >= 0 && index < firstVisible) {
          firstVisible = index;
          update();
          replies[index].scrollIntoView();
        }
      }

      button.addEventListener("click", function () {
        if (button.disabled) return;
        button.disabled = true;
        history.setAttribute("aria-busy", "true");
        label.textContent = message("revealingReplies", "Showing older replies…");
        // Let the browser paint the busy state before revealing content; no timed wait.
        window.requestAnimationFrame(function () {
          window.requestAnimationFrame(function () {
            var previousFirst = firstVisible;
            firstVisible = Math.max(0, firstVisible - batchSize);
            update();
            replies.slice(firstVisible, previousFirst).forEach(function (reply) {
              reply.classList.add("is-newly-revealed");
              reply.addEventListener("animationend", function () {
                reply.classList.remove("is-newly-revealed");
              }, { once: true });
            });
            history.removeAttribute("aria-busy");
            button.disabled = false;
            status.textContent = firstVisible === 0
              ? message("allRepliesShown", "All %d replies are now shown.").replace("%d", replies.length)
              : progress.textContent;
            // Keep keyboard focus useful when the final batch removes the control.
            var first = replies[firstVisible];
            if (first) {
              first.tabIndex = -1;
              first.focus({ preventScroll: true });
            }
          });
        });
      });
      update();
      revealLinkedReply();
      window.addEventListener("hashchange", revealLinkedReply);
    });
  }

  document.addEventListener("DOMContentLoaded", function () {
    setupDateTimes();
    setupBrandIcon();
    setupReplyAvatars();
    setupReplyHistory();
    setupNavigation();
    setupPasswordToggles();
    setupPasswordStrength();
    setupSubmitLocks();
    setupCodeBlocks();
  });
})();
