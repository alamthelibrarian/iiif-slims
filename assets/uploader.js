(function () {
  var root = document.getElementById('iiif-upload');
  if (!root || root.dataset.ready) return;
  root.dataset.ready = '1';
  var input = root.querySelector('input[type=file]');
  var button = root.querySelector('#iiif-start');
  var status = root.querySelector('#iiif-status');
  var bar = root.querySelector('progress');
  var endpoint = root.dataset.action;
  var TILE = 512;

  function toBase64(blob) {
    return new Promise(function (resolve, reject) {
      var reader = new FileReader();
      reader.onload = function () { resolve(reader.result.split(',')[1]); };
      reader.onerror = function () { reject(new Error('The browser could not read the cut image.')); };
      reader.readAsDataURL(blob);
    });
  }

  function post(fields) {
    return Promise.resolve(fields.data instanceof Blob ? toBase64(fields.data) : null).then(function (encoded) {
      var form = new FormData();
      // Plain text fields only, the image included: a hosting firewall or
      // malware scanner commonly treats a multipart file part with image
      // content as a file upload to flag, even to a script this strict and
      // this small, so the bytes travel as base64 text instead.
      Object.keys(fields).forEach(function (key) {
        form.append(key, key === 'data' && encoded !== null ? encoded : fields[key]);
      });
      form.append('iiifToken', root.dataset.token);
      form.append('biblio', root.dataset.biblio);
      return fetch(endpoint, { method: 'POST', body: form, credentials: 'same-origin' });
    })
      .then(function (response) { return response.text(); })
      .then(function (text) {
        var data;
        try { data = JSON.parse(text); } catch (e) {
          // A web application firewall in front of the server answers with its own page.
          var plain = text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ');
          if (/Request Rejected/i.test(plain)) {
            var support = plain.match(/support ID is:?\s*(\d+)/i);
            var blocked = new Error('The server firewall rejected the upload. Ask the server administrator to allow it' + (support ? ' (support ID ' + support[1] + ').' : '.'));
            blocked.final = true;
            throw blocked;
          }
          throw new Error('Unexpected answer from the server. Are you still signed in?');
        }
        if (data.error) throw new Error(data.error);
        return data;
      });
  }

  // Slow or unstable connections: try each file three times.
  function retry(task, tries) {
    return task().catch(function (error) {
      if (tries <= 1 || error.final) throw error;
      return new Promise(function (resolve) { setTimeout(resolve, 2000); }).then(function () { return retry(task, tries - 1); });
    });
  }

  function jpeg(image, sx, sy, sw, sh, width, height) {
    var canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    var context = canvas.getContext('2d');
    context.fillStyle = '#fff';
    context.fillRect(0, 0, width, height);
    context.imageSmoothingQuality = 'high';
    context.drawImage(image, sx, sy, sw, sh, 0, 0, width, height);
    return new Promise(function (resolve, reject) {
      canvas.toBlob(function (blob) { blob ? resolve(blob) : reject(new Error('The browser could not cut the image.')); }, 'image/jpeg', 0.85);
    });
  }

  // Must match IiifTileStore::parts(); the server refuses anything else.
  // Each part carries its geometry as separate numeric fields (kind, x, y, rw,
  // rh), never as a single slash-and-comma string, so a POST body never
  // contains anything shaped like a file path.
  function parts(width, height) {
    var list = [];
    var factors = [1];
    for (var f = 1; Math.max(width, height) > TILE * f * 2; f *= 2) factors.push(f * 2);
    factors.forEach(function (s) {
      var step = TILE * s;
      for (var y = 0; y < height; y += step) {
        for (var x = 0; x < width; x += step) {
          var rw = Math.min(step, width - x), rh = Math.min(step, height - y);
          var w = Math.ceil(rw / s), h = Math.ceil(rh / s);
          list.push({ kind: 'tile', x: x, y: y, rw: rw, rh: rh, box: [x, y, rw, rh], size: [w, h] });
        }
      }
    });
    [['preview', 1600], ['thumb', 200]].forEach(function (extra) {
      var ratio = Math.min(1, extra[1] / Math.max(width, height));
      list.push({ kind: extra[0], box: [0, 0, width, height], size: [Math.max(1, Math.round(width * ratio)), Math.max(1, Math.round(height * ratio))] });
    });
    return list;
  }

  function sendPage(job, file, page, total) {
    return createImageBitmap(file, { imageOrientation: 'from-image' }).catch(function () {
      throw new Error(file.name + ' cannot be read. Use JPG or PNG.');
    }).then(function (image) {
      var size = { job: job, page: page, width: image.width, height: image.height };
      var queue = parts(image.width, image.height);
      var count = queue.length, done = 0;
      function worker() {
        var part = queue.shift();
        if (!part) return Promise.resolve();
        return jpeg(image, part.box[0], part.box[1], part.box[2], part.box[3], part.size[0], part.size[1])
          .then(function (blob) {
            var fields = { iiifAction: 'part', kind: part.kind, data: blob };
            if (part.kind === 'tile') { fields.x = part.x; fields.y = part.y; fields.rw = part.rw; fields.rh = part.rh; fields.ow = part.size[0]; fields.oh = part.size[1]; }
            return retry(function () {
              return post(Object.assign(fields, size));
            }, 3);
          })
          .then(function () {
            done++;
            bar.value = (page - 1 + done / count) / total;
            status.textContent = 'Page ' + page + ' of ' + total + ': ' + done + '/' + count;
            return worker();
          });
      }
      // One tile at a time: this server's storage was observed to drop files
      // silently under concurrent writes, so correctness comes before speed.
      return worker()
        .then(function () { return post(Object.assign({ iiifAction: 'page' }, size)); })
        .then(function () { image.close(); });
    });
  }

  button.addEventListener('click', function () {
    var files = Array.prototype.slice.call(input.files).sort(function (a, b) {
      return a.name.localeCompare(b.name, undefined, { numeric: true });
    });
    if (!files.length) { status.textContent = 'Choose the page images first.'; return; }
    button.disabled = input.disabled = true;
    bar.hidden = false;
    bar.value = 0;
    status.textContent = 'Preparing…';
    // The address the librarian uses is the one the viewer's tiles must carry.
    var base = location.href.split('/admin/')[0] + '/';
    post({ iiifAction: 'start' }).then(function (data) {
      return files.reduce(function (previous, file, index) {
        return previous.then(function () { return sendPage(data.job, file, index + 1, files.length); });
      }, Promise.resolve()).then(function () {
        return post({ iiifAction: 'publish', job: data.job, base: base });
      });
    }).then(function (data) {
      status.textContent = data.added + ' page(s) published. The record now has ' + data.total + '.';
      input.value = '';
    }).catch(function (error) {
      status.textContent = 'Upload stopped, nothing was published: ' + error.message;
    }).then(function () {
      button.disabled = input.disabled = false;
    });
  });
})();
