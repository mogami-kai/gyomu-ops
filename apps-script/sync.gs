// 回答をアプリへ送る。make_forms.gs と同じ Apps Script のプロジェクトに、ファイルを1つ足して貼る。
// 1. プロジェクトの設定 →「スクリプト プロパティ」に2つ足す
//      APP_URL     アプリの受け口（https://〜/hook/form）
//      FORM_SECRET アプリの .env の FORM_SECRET と同じ値（32文字以上）
// 2. setupSync を1回だけ実行する（答えが来たら送る・1時間ごとの見直し、の2つの自動実行が入る）
// 3. 前の答えを全部送り直したいときは resendAll を実行する（多いときは区切って、1分後に続きを自動で送る）
// 送れなかった答えは次の見直しで送り直す（5回まで）。残ったときは Apps Script から持ち主にメールが届く
// アプリは同じ答えを何度受け取っても1件にする。直した答えは新しいほうで上書きする。

var SYNC_KEYS = {
  TRAVEL_ID: 'travel', RECEIPT_ID: 'receipt', INVOICE_ID: 'invoice',
  SHIFT_ID: 'shift', ROSTER_ID: 'roster', PARTNER_ID: 'partner'
};

function setupSync() {
  var p = PropertiesService.getScriptProperties();
  if (!p.getProperty('APP_URL') || (p.getProperty('FORM_SECRET') || '').length < 32) {
    throw new Error('スクリプト プロパティに APP_URL と FORM_SECRET（32文字以上）を入れてから実行してください');
  }
  ScriptApp.getProjectTriggers().forEach(function (t) {
    if (['onAnswer_', 'reconcile', 'continueSync_'].indexOf(t.getHandlerFunction()) >= 0) ScriptApp.deleteTrigger(t);
  });
  Object.keys(SYNC_KEYS).forEach(function (k) {
    var id = p.getProperty(k);
    if (id) ScriptApp.newTrigger('onAnswer_').forForm(id).onFormSubmit().create();
  });
  ScriptApp.newTrigger('reconcile').timeBased().everyHours(1).create();
  reconcile();
  Logger.log('入れました。答えが来るたびに送り、1時間ごとに送り漏れを見直します。');
}

function onAnswer_(e) {
  var key = formKey_(e.source.getId());
  if (key) send_(key, e.response);
}

// 1時間ごと：フォームごとに、前に送り終えた所から2時間さかのぼって、届いた答え・直した答えを送る（送り漏れの拾い直し）
function reconcile() {
  sync_(false);
}

// 前の答えを全部送り直す。多いときは4分半ごとに区切り、1分後に続きを自動で送る
function resendAll() {
  sync_(true);
}

function continueSync_() {
  sync_(false);
}

var BUDGET_MS = 4.5 * 60 * 1000; // Apps Script は1回6分まで。その前に区切る
var MAX_TRIES = 5;

function sync_(all) {
  var p = PropertiesService.getScriptProperties();
  var start = Date.now(), sent = 0, done = true;
  var partial = p.getProperty('SYNC_PARTIAL') === '1'; // 前の回を区切った：さかのぼらずに続きから
  var failed = JSON.parse(p.getProperty('SYNC_FAILED') || '{}'); // 'form|答えのID' → {tries, msg}
  var left = function () { return Date.now() - start < BUDGET_MS; };
  var formId = {};
  Object.keys(SYNC_KEYS).forEach(function (k) { if (p.getProperty(k)) formId[SYNC_KEYS[k]] = p.getProperty(k); });

  // 前に送れなかった答えを先に送り直す（MAX_TRIES 回まで。それより後は一覧に残すだけ）
  Object.keys(failed).forEach(function (fk) {
    var key = fk.split('|')[0], rid = fk.slice(key.length + 1), f = failed[fk];
    if (!left() || f.tries >= MAX_TRIES || !formId[key]) return;
    try {
      send_(key, FormApp.openById(formId[key]).getResponse(rid));
      delete failed[fk];
      sent++;
    } catch (err) {
      failed[fk] = { tries: f.tries + 1, msg: String(err.message).slice(0, 200) };
    }
  });

  // 1件送れなくても止めない：送れなかった物は SYNC_FAILED に残し、送り終えた所（SINCE_フォーム）は進める
  Object.keys(formId).forEach(function (key) {
    if (!done) return;
    var prop = 'SINCE_' + key;
    var since = all ? 0 : Math.max(0, Number(p.getProperty(prop) || p.getProperty('SYNC_SINCE') || 0) - (partial ? 0 : 2 * 3600 * 1000));
    var f = FormApp.openById(formId[key]);
    var rs = since > 0 ? f.getResponses(new Date(since)) : f.getResponses();
    rs.sort(function (a, b) { return a.getTimestamp().getTime() - b.getTimestamp().getTime(); });
    var last = null;
    for (var i = 0; i < rs.length; i++) {
      if (!left()) { done = false; break; }
      var r = rs[i], fk = key + '|' + r.getId();
      try {
        send_(key, r);
        delete failed[fk];
        sent++;
      } catch (err) {
        failed[fk] = { tries: ((failed[fk] || {}).tries || 0) + 1, msg: String(err.message).slice(0, 200) };
      }
      last = r.getTimestamp().getTime();
    }
    if (last !== null) p.setProperty(prop, String(last));
  });
  p.setProperty('SYNC_FAILED', JSON.stringify(failed));
  p.setProperty('SYNC_PARTIAL', done ? '0' : '1');

  ScriptApp.getProjectTriggers().forEach(function (t) {
    if (t.getHandlerFunction() === 'continueSync_') ScriptApp.deleteTrigger(t);
  });
  if (!done) {
    ScriptApp.newTrigger('continueSync_').timeBased().after(60 * 1000).create();
    Logger.log('送った答え ' + sent + ' 件。多いので区切りました（1分後に続きを送ります）');
  } else {
    Logger.log('送った答え ' + sent + ' 件');
  }
  var ng = Object.keys(failed);
  if (ng.length) {
    // 失敗で終えると、Apps Script から持ち主にメールが届く（送れなかった答えに気づけるように）
    throw new Error('送れなかった答え ' + ng.length + ' 件（次の見直しで送り直します）\n' + ng.map(function (fk) {
      return fk + '（' + failed[fk].tries + '回）' + failed[fk].msg;
    }).join('\n'));
  }
}

function formKey_(formId) {
  var p = PropertiesService.getScriptProperties();
  var keys = Object.keys(SYNC_KEYS);
  for (var i = 0; i < keys.length; i++) {
    if (p.getProperty(keys[i]) === formId) return SYNC_KEYS[keys[i]];
  }
  return null;
}

// 答えを送ってから、写真を1枚ずつ送る（Apps Script が1回に送れるのは 50MB まで。領収書は 10枚×10MB まで来る）。
// アプリは同じ答えを1件にまとめ、写真は足していく
function send_(form, r) {
  var answers = {}, uploads = [];
  r.getItemResponses().forEach(function (ir) {
    var item = ir.getItem(), title = item.getTitle(), v = ir.getResponse();
    answers[title] = v;
    if (item.getType() === FormApp.ItemType.FILE_UPLOAD) {
      (v || []).forEach(function (fid) { uploads.push({ question: title, id: fid }); });
    }
  });
  var payload = {
    form: form,
    response_id: r.getId(),
    email: r.getRespondentEmail() || '',
    submitted_at: Utilities.formatDate(r.getTimestamp(), 'Asia/Tokyo', "yyyy-MM-dd'T'HH:mm:ssXXX"),
    answers: answers,
    files: []
  };
  post_(payload);
  uploads.forEach(function (u) {
    var file = DriveApp.getFileById(u.id), blob = file.getBlob();
    payload.files = [{
      question: u.question, file_id: u.id, name: file.getName(),
      mime: blob.getContentType(), data: Utilities.base64Encode(blob.getBytes())
    }];
    post_(payload);
  });
}

function post_(payload) {
  var p = PropertiesService.getScriptProperties();
  var body = JSON.stringify(payload);
  var ts = String(Math.floor(Date.now() / 1000));
  var mac = Utilities.computeHmacSha256Signature(ts + '.' + body, p.getProperty('FORM_SECRET'), Utilities.Charset.UTF_8);
  var res = UrlFetchApp.fetch(p.getProperty('APP_URL'), {
    method: 'post', contentType: 'application/json; charset=utf-8',
    payload: Utilities.newBlob('').setDataFromString(body, 'UTF-8'),
    headers: { 'X-Timestamp': ts, 'X-Signature': hex_(mac) }, muteHttpExceptions: true
  });
  if (res.getResponseCode() !== 200) {
    throw new Error('アプリが受け取りませんでした（' + res.getResponseCode() + '）' + res.getContentText().slice(0, 200));
  }
}

function hex_(bytes) {
  return bytes.map(function (b) { return ('0' + (b & 0xff).toString(16)).slice(-2); }).join('');
}
