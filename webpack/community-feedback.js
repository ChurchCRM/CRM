const list = document.getElementById("communityFeedbackList");
if (list) {
  window.CRM.APIRequest({
    method: "GET",
    path: "community-feedback",
    suppressErrorDialog: true,
  })
    .done((data) => {
      const items = Array.isArray(data.items) ? data.items : [];
      const count = Number(data.count) || items.length;
      const badge = document.getElementById("communityFeedbackCount");
      if (badge) {
        badge.innerText = String(count);
        badge.classList.toggle("d-none", count === 0);
      }
      renderCommunityFeedback(list, items);
    })
    .fail(() => {
      renderCommunityFeedback(list, []);
    });
}

function renderCommunityFeedback(list, items) {
  const voting = items.filter((item) => item.stage !== "selected");
  const selected = items.filter((item) => item.stage === "selected");
  const header = document.getElementById("communityFeedbackHeader");
  const selectedStat = document.getElementById("communityFeedbackSelectedStat");
  const votingStat = document.getElementById("communityFeedbackVotingStat");
  const selectedCount = document.getElementById("communityFeedbackSelectedCount");
  const votingCount = document.getElementById("communityFeedbackVotingCount");
  if (header) {
    header.classList.toggle("d-none", items.length === 0);
  }
  if (selectedStat) {
    selectedStat.classList.toggle("d-none", selected.length === 0);
  }
  if (votingStat) {
    votingStat.classList.toggle("d-none", voting.length === 0);
  }
  if (selectedCount) {
    selectedCount.textContent = String(selected.length);
  }
  if (votingCount) {
    votingCount.textContent = String(voting.length);
  }

  list.replaceChildren();
  if (items.length === 0) {
    const col = document.createElement("div");
    col.className = "col-12";
    const card = document.createElement("div");
    card.className = "card";
    const body = document.createElement("div");
    body.className = "card-body";
    const empty = document.createElement("p");
    empty.textContent = list.dataset.empty || "";
    const link = document.createElement("a");
    link.className = "btn btn-outline-primary";
    link.target = "_blank";
    link.rel = "noopener noreferrer";
    link.href = list.dataset.discussionsUrl || "https://github.com/ChurchCRM/CRM/discussions";
    link.textContent = list.dataset.viewAll || "";
    body.append(empty, link);
    card.append(body);
    col.append(card);
    list.append(col);
    return;
  }

  const appendSection = (sectionItems, isSelected) => {
    if (sectionItems.length === 0) {
      return;
    }
    const col = document.createElement("div");
    col.className = "col-12";
    const card = document.createElement("div");
    card.className = "card community-feedback-section";
    card.dataset.stage = isSelected ? "selected" : "voting";

    const cardHeader = document.createElement("div");
    cardHeader.className = "card-header";
    const heading = document.createElement("h2");
    heading.className = "card-title mb-0";
    heading.textContent = isSelected ? list.dataset.selectedHeading || "" : list.dataset.votingHeading || "";
    const count = document.createElement("span");
    count.className =
      "badge community-feedback-count ms-auto " +
      (isSelected ? "bg-success-lt text-success" : "bg-primary-lt text-primary");
    count.textContent = String(sectionItems.length);
    cardHeader.append(heading, count);

    const appendItem = (parent, item) => {
      const row = document.createElement("div");
      row.className =
        "community-feedback-item d-flex flex-column flex-sm-row align-items-stretch align-items-sm-center gap-3 p-3";
      const text = document.createElement("div");
      text.className = "flex-fill";
      const note = isSelected ? item.statusNote : item.category;
      if (note) {
        const badge = document.createElement("span");
        badge.className = "badge mb-2 " + (isSelected ? "bg-success-lt text-success" : "bg-primary-lt text-primary");
        badge.textContent = note;
        text.append(badge);
      }
      const title = document.createElement("h3");
      title.className = "h4 mb-1";
      title.textContent = item.title || "";
      const summary = document.createElement("p");
      summary.className = "text-body-secondary mb-0";
      summary.textContent = item.summary || "";
      text.append(title, summary);
      const link = document.createElement("a");
      link.target = "_blank";
      link.rel = "noopener noreferrer";
      link.className = "btn flex-shrink-0 " + (isSelected ? "btn-outline-primary" : "btn-primary");
      link.href = isSelected ? item.trackingUrl || "#" : item.discussionUrl || "#";
      link.textContent = isSelected ? list.dataset.seeWork || "" : list.dataset.voteLabel || "";
      row.append(text, link);
      parent.append(row);
    };

    card.append(cardHeader);
    sectionItems.forEach((item, index) => {
      const wrap = document.createElement("div");
      if (index < sectionItems.length - 1) {
        wrap.className = "border-bottom";
      }
      appendItem(wrap, item);
      card.append(wrap);
    });

    col.append(card);
    list.append(col);
  };

  appendSection(selected, true);
  appendSection(voting, false);
}
