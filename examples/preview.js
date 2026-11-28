'use strict';

const form = document.querySelector('#preview-form');
const pageUrl = document.querySelector('#page-url');
const apiKey = document.querySelector('#api-key');
const submit = form.querySelector('button');
const status = document.querySelector('#status');
const heading = document.querySelector('#result-heading');
const image = document.querySelector('#preview-image');
const source = document.querySelector('#preview-source');
const title = document.querySelector('#preview-title');
const description = document.querySelector('#preview-description');
const sampleCredit = document.querySelector('#sample-credit');

function httpUrl(value) {
  try {
    const url = new URL(value);
    return (url.protocol === 'https:' || url.protocol === 'http:') && !url.username && !url.password
      ? url
      : null;
  } catch {
    return null;
  }
}

function renderPreview(preview) {
  const url = httpUrl(preview.url);
  const previewImage = httpUrl(preview.image);

  source.hidden = !url;
  if (url) {
    source.href = url.href;
    source.textContent = url.hostname;
  }
  title.textContent = preview.title || url?.hostname || 'Untitled page';
  description.textContent = preview.description || '';
  description.hidden = !preview.description;
  image.hidden = !previewImage;
  image.alt = '';
  if (previewImage) {
    image.src = previewImage.href;
  } else {
    image.removeAttribute('src');
  }
  sampleCredit.hidden = true;
  heading.textContent = 'Preview';
}

image.addEventListener('error', () => {
  image.hidden = true;
});

form.addEventListener('submit', async (event) => {
  event.preventDefault();
  const url = httpUrl(pageUrl.value.trim());
  if (!url) {
    status.dataset.error = 'true';
    status.textContent = 'Enter a valid HTTP or HTTPS URL.';
    return;
  }

  submit.disabled = true;
  status.dataset.error = 'false';
  status.textContent = 'Fetching metadata…';
  try {
    const endpoint = new URL('../index.php', window.location.href);
    endpoint.searchParams.set('url', url.href);
    const response = await fetch(endpoint, {
      headers: { Authorization: 'Bearer ' + apiKey.value.trim() },
    });
    const result = await response.json();
    if (!response.ok) {
      status.dataset.error = 'true';
      status.textContent = result.error || 'The request could not be completed.';
      return;
    }
    renderPreview(result);
    status.textContent = 'Preview updated.';
  } catch {
    status.dataset.error = 'true';
    status.textContent = 'Could not read the API response. Check that LinkMeta is running.';
  } finally {
    submit.disabled = false;
  }
});
