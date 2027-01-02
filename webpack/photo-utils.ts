/**
 * Photo utilities for Person and Family views
 * Handles lightbox display and photo deletion
 */

import { buildAPIUrl } from "./api-utils";

/**
 * Scale an image down to fit within maxWidth x maxHeight, never up. Images already
 * inside the box are returned untouched. JPEG stays JPEG; everything else becomes PNG
 * so transparency survives.
 *
 * With asJpeg the picture is always redrawn as a JPEG on white, which also drops its
 * metadata, the location included.
 */
export function shrinkToBox(blob: Blob, maxWidth: number, maxHeight: number, asJpeg = false): Promise<Blob> {
  return new Promise((resolve, reject) => {
    const url = URL.createObjectURL(blob);
    const img = new Image();
    img.onload = () => {
      URL.revokeObjectURL(url);
      const scale = Math.min(1, maxWidth / img.naturalWidth, maxHeight / img.naturalHeight);
      if (scale === 1 && !asJpeg) {
        resolve(blob);
        return;
      }
      const canvas = document.createElement("canvas");
      canvas.width = Math.max(1, Math.round(img.naturalWidth * scale));
      canvas.height = Math.max(1, Math.round(img.naturalHeight * scale));
      const context = canvas.getContext("2d");
      if (!context) {
        reject(new Error("Could not resize the image"));
        return;
      }
      if (asJpeg) {
        context.fillStyle = "#fff";
        context.fillRect(0, 0, canvas.width, canvas.height);
      }
      context.imageSmoothingQuality = "high";
      context.drawImage(img, 0, 0, canvas.width, canvas.height);
      canvas.toBlob(
        (shrunk) => (shrunk ? resolve(shrunk) : reject(new Error("Could not resize the image"))),
        asJpeg || blob.type === "image/jpeg" ? "image/jpeg" : "image/png",
        0.9,
      );
    };
    img.onerror = () => {
      URL.revokeObjectURL(url);
      reject(new Error("This browser cannot open that image. Choose a JPEG or PNG."));
    };
    img.src = url;
  });
}

/**
 * Show photo in a lightbox modal
 * @param entityType - 'person' or 'family'
 * @param entityId - The ID of the person or family
 */
export function showPhotoLightbox(entityType: string, entityId: number | string): void {
  // Always use the photo API endpoint for consistent loading
  const imageSrc = buildAPIUrl(`${entityType}/${entityId}/photo`);

  // Create lightbox overlay
  const lightbox = document.createElement("div");
  lightbox.id = "photo-lightbox";
  lightbox.className = "photo-lightbox";

  const closeBtn = document.createElement("button");
  closeBtn.innerHTML = '<i class="fa-solid fa-times"></i>';
  closeBtn.className = "photo-lightbox-close";

  const img = document.createElement("img");
  img.src = imageSrc;
  img.className = "photo-lightbox-image";

  lightbox.appendChild(closeBtn);
  lightbox.appendChild(img);
  document.body.appendChild(lightbox);

  // Close on background click or close button (not on image)
  const closeLightbox = () => lightbox.remove();
  lightbox.addEventListener("click", (e) => {
    if (e.target === lightbox) closeLightbox();
  });
  closeBtn.addEventListener("click", closeLightbox);

  // Prevent image clicks from bubbling to lightbox
  img.addEventListener("click", (e) => {
    e.stopPropagation();
  });

  // Close on escape key
  const escHandler = (e: KeyboardEvent) => {
    if (e.key === "Escape") {
      closeLightbox();
      document.removeEventListener("keydown", escHandler);
    }
  };
  document.addEventListener("keydown", escHandler);
}

/**
 * Delete a photo and reload the page
 * @param entityType - 'person' or 'family'
 * @param entityId - The ID of the person or family
 */
export function deletePhoto(entityType: string, entityId: number | string): void {
  window.CRM?.APIRequest?.({
    method: "DELETE",
    path: `${entityType}/${entityId}/photo`,
  }).done(() => {
    location.reload();
  });
}
