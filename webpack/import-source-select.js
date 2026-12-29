const source = document.getElementById("import-source");
const guides = document.querySelectorAll("#import-source-guide [data-source]");

if (source) {
  const showGuide = () => {
    for (const guide of guides) {
      guide.hidden = guide.dataset.source !== source.value;
    }
  };

  source.addEventListener("change", showGuide);
  window.addEventListener("pageshow", showGuide);
  showGuide();
}
