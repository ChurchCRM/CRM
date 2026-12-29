function initializeFamilyView() {
  // Print button
  $("#printFamily").on("click", () => {
    window.print();
  });

  if (!window.CRM.currentActive) {
    $("#family-deactivated").removeClass("d-none");
  }

  // Check if family has a photo (uploaded or gravatar) and show/hide view button accordingly
  // Query the avatar info endpoint to see if there's an actual photo to display
  fetch(`${window.CRM.root}/api/family/${window.CRM.currentFamily}/avatar`)
    .then((response) => response.json())
    .then((data) => {
      // Show view button only if there's an actual uploaded photo (hasPhoto=true)
      if (data.hasPhoto) {
        $("#view-larger-image-btn").removeClass("d-none");
        $("#view-larger-image-btn").removeClass("d-none");
      } else {
        // Keep hidden for initials/gravatar only
        $("#view-larger-image-btn").addClass("d-none");
        $("#view-larger-image-btn").addClass("d-none");
      }
    })
    .catch((error) => {
      console.error("Failed to fetch avatar info:", error);
      $("#view-larger-image-btn").addClass("d-none");
      $("#view-larger-image-btn").addClass("d-none");
    });

  window.CRM.APIRequest({
    path: `family/${window.CRM.currentFamily}/nav`,
  }).then((data) => {
    if (data?.PreFamilyId) {
      $("#lastFamily").attr("href", `${window.CRM.root}/people/family/${data.PreFamilyId}`);
    } else {
      $("#lastFamily").addClass("disabled").attr("aria-disabled", "true").removeAttr("href");
    }

    if (data?.NextFamilyId) {
      $("#nextFamily").attr("href", `${window.CRM.root}/people/family/${data.NextFamilyId}`);
    } else {
      $("#nextFamily").addClass("disabled").attr("aria-disabled", "true").removeAttr("href");
    }
  });

  $(".remove-family-property-btn").on("click", function () {
    const propertyId = $(this).data("property_id");
    window.CRM.confirmAction("", i18next.t("Are you sure you want to unassign this property?"), () => {
      window.CRM.APIRequest({
        method: "DELETE",
        path: `people/properties/family/${window.CRM.currentFamily}/${propertyId}`,
      }).done(() => {
        location.reload();
      });
    });
  });

  $("#onlineVerify").on("click", () => {
    window.CRM.APIRequest({
      method: "POST",
      path: `family/${window.CRM.currentFamily}/verify`,
    }).then(() => {
      $("#confirm-verify").modal("hide");
      showGlobalMessage(i18next.t("Verification email sent"), "success");
    });
  });

  $("#verifyNow").on("click", () => {
    window.CRM.APIRequest({
      method: "POST",
      path: `family/${window.CRM.currentFamily}/verify/now`,
    }).then(() => {
      $("#confirm-verify").modal("hide");
      showGlobalMessage(i18next.t("Verification recorded"), "success");
    });
  });

  $("#approveFamily").on("click", () => {
    window.CRM.APIRequest({
      method: "POST",
      path: `family/${window.CRM.currentFamily}/approve-review`,
    }).then((data) => {
      if (!data.cannotSignIn) {
        window.location.reload();
        return;
      }
      window.CRM.showNoInvitationNotice(data.cannotSignIn, () => window.location.reload());
    });
  });

  $("#verifyDownloadPDF").on("click", () => {
    window.open(`${window.CRM.root}/people/report/verify?familyId=${window.CRM.currentFamily}`, "_blank");
    $("#confirm-verify").modal("hide");
  });

  // Photos
  $("#deletePhoto").on("click", () => {
    window.CRM.deletePhoto("family", window.CRM.currentFamily);
  });

  $("#view-larger-image-btn").on("click", (e) => {
    e.preventDefault();
    window.CRM.showPhotoLightbox("family", window.CRM.currentFamily);
  });

  // .view-family-photo / .view-person-photo click handlers are registered
  // globally in avatar-loader.ts

  $("#activateDeactivate").on("click", () => {
    const popupTitle = window.CRM.currentActive ? i18next.t("Set Inactive") : i18next.t("Set Active");
    const safeFamilyName = window.CRM.escapeHtml(window.CRM.currentFamilyName);
    const popupMessage = window.CRM.currentActive
      ? `${i18next.t("Please confirm setting this family inactive")}: ${safeFamilyName}`
      : `${i18next.t("Please confirm setting this family active")}: ${safeFamilyName}`;

    window.CRM.confirmAction(popupTitle, `<p class="text-danger">${popupMessage}</p>`, () => {
      window.CRM.APIRequest({
        method: "POST",
        path: `family/${window.CRM.currentFamily}/activate/${!window.CRM.currentActive}`,
      }).then((data) => {
        if (!data.success) return;
        const showFamily = () => {
          window.location.href = `${window.CRM.root}/people/family/${window.CRM.currentFamily}`;
        };
        if (!data.message) return showFamily();
        window.CRM.alertAction(i18next.t("Family members updated"), window.CRM.escapeHtml(data.message), {
          onClose: showFamily,
        });
      });
    });
  });

  // Since date filter: save preference then reload page (server-side filter)
  $("#ShowSinceDate").on("changeDate", function () {
    const val = $(this).val();
    window.CRM.APIRequest({
      method: "POST",
      path: `user/${window.CRM.userId}/setting/finance.show.since`,
      dataType: "json",
      data: JSON.stringify({ value: val }),
    }).then(() => {
      window.location.reload();
    });
  });

  // Check if MailChimp plugin is active via API and load data if so
  // Only check if family has email (mailchimp-status-container is rendered conditionally in PHP)
  if ($("#mailchimp-status-container").length > 0 && window.CRM.familyEmail) {
    $.ajax({
      type: "GET",
      dataType: "json",
      url: `${window.CRM.root}/plugins/status/mailchimp`,
      success: (pluginData) => {
        if (pluginData.success && pluginData.isActive && pluginData.isConfigured) {
          // Show the MailChimp status container
          $("#mailchimp-status-container").removeClass("d-none");

          // Load the family's MailChimp data
          $.ajax({
            type: "GET",
            dataType: "json",
            url: `${window.CRM.root}/plugins/mailchimp/api/family/${window.CRM.currentFamily}`,
            success: (data) => {
              if (!data || data.length === 0) {
                $("#mailchimp-status").html(i18next.t("Not Subscribed"));
                return;
              }
              for (const emailData of data) {
                let textVal = "";
                const lists = emailData.list || [];
                for (const list of lists) {
                  const listName = window.CRM.escapeHtml(list.name || "");
                  const listStatus = window.CRM.escapeHtml(String(list.status || ""));
                  const listOpenRate = list.stats?.avg_open_rate || 0;
                  if (list.status !== 404) {
                    textVal += `${listName} (${listStatus}) - ${(listOpenRate * 100).toFixed(2)}% ${i18next.t("open rate")}`;
                  }
                }
                if (textVal === "") {
                  textVal = i18next.t("Not Subscribed");
                }
                $("#mailchimp-status").text(textVal);
              }
            },
            error: () => {
              $("#mailchimp-status").html(`<span class="text-muted">${i18next.t("Unable to load")}</span>`);
            },
          });
        }
      },
    });
  }
}

// Wait for locales to load before initializing
$(document).ready(() => {
  window.CRM.onLocalesReady(initializeFamilyView);
});
