/**
 * Zip Upload for Gallery 3: lets the Add photos window (Dropzone) take zip files.
 * A zip is sent in pieces, read on the server, and added a few photos at a time,
 * with progress on the zip's tile and a short report under the drop area.
 */
var zipUpload = (function ($) {
  "use strict";

  function isZip(file) {
    return /\.zip$/i.test((file && file.name) || "");
  }

  function fill(text, values) {
    return text.replace(/%(\w+)/g, function (match, key) {
      return values.hasOwnProperty(key) ? values[key] : match;
    });
  }

  function init(cfg) {
    var dz = window.myDropzone;
    if (!dz || dz.zipUpload) {
      return;
    }
    dz.zipUpload = true;
    var T = cfg.text;
    var busy = [];

    if (!document.getElementById("zu-css")) {
      var link = document.createElement("link");
      link.id = "zu-css";
      link.rel = "stylesheet";
      link.href = cfg.css;
      document.getElementsByTagName("head")[0].appendChild(link);
    }

    // Let the file chooser and the drop area take zips.
    if (dz.options.acceptedFiles) {
      dz.options.acceptedFiles += ",.zip,.ZIP,application/zip,application/x-zip-compressed";
      if (dz.hiddenFileInput) {
        dz.hiddenFileInput.setAttribute("accept", dz.options.acceptedFiles);
      }
    }
    $(dz.element).find(".dz-message span").text(T.hint);

    // Zips go to this module, in pieces; photos and videos go on as before.
    var photoUrl = dz.options.url;
    dz.options.url = function (files) {
      if (isZip(files[0])) {
        return cfg.chunk;
      }
      return typeof photoUrl === "function" ? photoUrl.apply(this, arguments) : photoUrl;
    };
    var photoTimeout = dz.options.timeout;
    dz.options.timeout = function (files) {
      return isZip(files[0]) ? 0 : photoTimeout;   // a slow line may need minutes per piece
    };
    dz.options.chunkSize = cfg.chunkSize;
    dz.options.retryChunks = true;
    dz.options.retryChunksLimit = 3;

    // Don't send a piece again when the server refused the zip itself (not a zip, too big...).
    var handleUploadError = dz._handleUploadError;
    dz._handleUploadError = function (files, xhr) {
      if (files[0] && files[0].upload.chunked && xhr && xhr.status >= 400 && xhr.status < 500 &&
          xhr.status !== 409) {
        var chunk = this._getChunk(files[0], xhr);
        if (chunk) {
          chunk.retries = this.options.retryChunksLimit;
        }
      }
      return handleUploadError.apply(this, arguments);
    };

    var photoAccept = dz.accept;
    dz.accept = function (file, done) {
      if (!isZip(file)) {
        return photoAccept.call(this, file, done);
      }
      if (!file.size) {
        return done(T.empty);
      }
      if (file.size > cfg.maxBytes) {
        return done(T.tooBig);
      }
      return done();
    };

    dz.on("addedfile", function (file) {
      if (!isZip(file)) {
        return;
      }
      file.upload.chunked = true;
      file.upload.totalChunkCount = Math.max(1, Math.ceil(file.size / cfg.chunkSize));
      $(file.previewElement).addClass("zu-zip");
      status(file, "");
    });

    dz.on("sending", function (file) {
      if (isZip(file)) {
        setBusy(file, true);
        status(file, T.sending);
      }
    });

    dz.on("error", function (file) {
      if (isZip(file)) {
        status(file, "");
        stop(file);
      }
    });

    // All pieces are on the server: ask it to read the zip, then add its photos.
    dz.options.chunksUploaded = function (file, done) {
      if (!isZip(file)) {
        return done();
      }
      status(file, T.reading);
      post(cfg.start, $(dz.element).serialize() + "&" + $.param({ uuid: file.upload.uuid }))
        .done(function (reply) {
          file.zipTotal = reply.total;
          file.zipReady = true;
          done();
        })
        .fail(function (xhr) {
          dz._errorProcessing([file], errorText(xhr) || T.failed, xhr);
        });
    };

    // Zips are added one after another: Gallery saves one photo at a time anyway.
    var adding = null;
    var waiting = [];
    dz.on("success", function (file) {
      if (isZip(file) && file.zipReady) {
        if (adding) {
          waiting.push(file);
          status(file, T.waiting);
        } else {
          begin(file);
        }
      }
    });

    function begin(file) {
      adding = file;
      status(file, fill(T.adding, { done: 0, total: file.zipTotal }));
      step(file, 0);
    }

    function next(file) {
      var at = $.inArray(file, waiting);
      if (at >= 0) {
        waiting.splice(at, 1);
      }
      if (adding !== file) {
        return;
      }
      adding = null;
      while (waiting.length) {
        var following = waiting.shift();
        if (!following.zipStopped) {
          return begin(following);
        }
      }
    }

    function step(file, failures) {
      if (file.zipStopped) {
        return;
      }
      post(cfg.step.replace("__ID__", file.upload.uuid), { csrf: cfg.csrf })
        .done(function (reply) {
          if (file.zipStopped) {
            return;
          }
          if (reply.result === "busy") {
            return setTimeout(function () { step(file, failures); }, 1000);
          }
          if (reply.done) {
            return finished(file, reply);
          }
          status(file, fill(T.adding, { done: reply.pos, total: reply.total }));
          step(file, 0);
        })
        .fail(function (xhr) {
          if (file.zipStopped) {
            return;
          }
          if ((xhr.status === 0 || xhr.status >= 500) && failures < 3) {
            return setTimeout(function () { step(file, failures + 1); }, 2000 * (failures + 1));
          }
          setBusy(file, false);
          showError(file, xhr.status === 0 || xhr.status >= 500 ? T.lost : (errorText(xhr) || T.failed));
          next(file);
        });
    }

    function finished(file, reply) {
      setBusy(file, false);
      var text = fill(reply.added === 1 ? T.addedOne : T.addedMany, { count: reply.added });
      if (reply.albums) {
        text += " " + fill(reply.albums === 1 ? T.albumsOne : T.albumsMany, { count: reply.albums });
      }
      status(file, text);
      report(file, text, reply);
      next(file);
    }

    // The zip's result stays readable under the drop area (Dropzone clears tiles after 5 s).
    function report(file, text, reply) {
      var $report = $("#zu-report");
      if (!$report.length) {
        $report = $('<div id="zu-report" aria-live="polite"></div>').insertAfter(dz.element);
      }
      var $item = $('<div class="zu-report-item"></div>');
      $item.append($("<strong></strong>").text(file.name), document.createTextNode(": " + text + (/[.!?…]$/.test(text) ? "" : ".")));
      if (reply.problem_count) {
        $item.append(list(T.problems, reply.problems, reply.problem_count, true));
      }
      if (reply.skipped_count) {
        $item.append(list(T.skipped, reply.skipped, reply.skipped_count, false));
      }
      $report.append($item);
    }

    function list(title, names, count, html) {
      var $details = $('<details class="zu-list"></details>');
      $details.append($("<summary></summary>").text(fill(title, { count: count })));
      var $ul = $("<ul></ul>");
      $.each(names, function (i, name) {
        var $li = $("<li></li>");
        if (html) {
          $li.html(name);   // the server escaped the file names in these
        } else {
          $li.text(name);
        }
        $ul.append($li);
      });
      if (count > names.length) {
        $ul.append($("<li></li>").text(fill(T.more, { count: count - names.length })));
      }
      return $details.append($ul);
    }

    function showError(file, message) {
      status(file, "");
      $(file.previewElement).removeClass("dz-success").addClass("dz-error")
        .find("[data-dz-errormessage]").text(message);
      report(file, message, {});
    }

    function status(file, text) {
      var $preview = $(file.previewElement);
      var $status = $preview.find(".zu-status");
      if (!$status.length) {
        $status = $('<div class="zu-status" role="status"></div>').appendTo($preview);
      }
      $status.text(text).toggle(!!text);
    }

    function setBusy(file, on) {
      var at = $.inArray(file, busy);
      if (on && at < 0) {
        busy.push(file);
      } else if (!on && at >= 0) {
        busy.splice(at, 1);
      }
      $("#g-upload-done").prop("disabled", busy.length > 0)
        .toggleClass("ui-state-disabled", busy.length > 0)
        .attr("title", busy.length ? T.busy : null);
    }

    // Stop a zip: on the server too, so its file doesn't sit there.
    function stop(file) {
      if (file.zipStopped) {
        return;
      }
      file.zipStopped = true;
      setBusy(file, false);
      next(file);
      post(cfg.cancel.replace("__ID__", file.upload.uuid), { csrf: cfg.csrf });
    }

    // Keep zip tiles (and their progress) until the zip is done; Dropzone removes tiles 5 s
    // after the upload itself, which for a zip is only the start.
    var removeFile = dz.removeFile;
    dz.removeFile = function (file) {
      if (isZip(file) && !file.zipRemovable) {
        return;
      }
      return removeFile.apply(this, arguments);
    };

    // "Cancel uploads" stops zips as well (the window's own handler skips them, see above).
    $("body").off("click.zipUpload").on("click.zipUpload", "#g-upload-cancel-all", function () {
      $.each(dz.files.slice(), function (i, file) {
        if (isZip(file)) {
          var running = !file.zipStopped && ($.inArray(file, busy) >= 0 ||
            file.status === window.Dropzone.UPLOADING || file.status === window.Dropzone.QUEUED);
          stop(file);
          file.zipRemovable = true;
          dz.removeFile(file);
          if (running) {
            report(file, T.stopped, {});
          }
        }
      });
    });

    $(window).off("beforeunload.zipUpload").on("beforeunload.zipUpload", function () {
      if (busy.length && $.contains(document, dz.element)) {
        return T.busy;
      }
    });
  }

  function post(url, data) {
    return $.ajax({ type: "POST", url: url, data: data, dataType: "json" });
  }

  function errorText(xhr) {
    try {
      var reply = JSON.parse(xhr.responseText);
      if (reply && reply.error) {
        return reply.error;
      }
    } catch (e) {}
    return xhr.status ? xhr.status + " " + (xhr.statusText || "") : "";
  }

  return { init: init };
}(jQuery));
