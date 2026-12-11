// 回答をアプリへ送る。make_forms.gs と同じ Apps Script のプロジェクトに、ファイルを1つ足して貼る。
// 1. プロジェクトの設定 →「スクリプト プロパティ」に2つ足す
//      APP_URL     アプリの受け口（https://〜/hook/form）
//      FORM_SECRET アプリの .env の FORM_SECRET と同じ値（32文字以上）
// 2. setupSync を1回だけ実行する（答えが来たら送る・1時間ごとの見直し、の2つの自動実行が入る）
// 3. 前の答えを全部送り直したいときは resendAll を実行する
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
    if (['onAnswer_', 'reconcile'].indexOf(t.getHandlerFunction()) >= 0) ScriptApp.deleteTrigger(t);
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

// 1時間ごと：前回から2時間さかのぼって、届いた答え・直した答えを送る（送り漏れの拾い直し）
function reconcile() {
  sendSince_(Number(PropertiesService.getScriptProperties().getProperty('SYNC_SINCE') || 0) - 2 * 3600 * 1000);
}

function resendAll() {
  sendSince_(0);
}

function sendSince_(since) {
  var p = PropertiesService.getScriptProperties();
  var start = Date.now(), sent = 0, failed = [];
  Object.keys(SYNC_KEYS).forEach(function (k) {
    var id = p.getProperty(k);
    if (!id) return;
    var f = FormApp.openById(id);
    var rs = since > 0 ? f.getResponses(new Date(since)) : f.getResponses();
    rs.forEach(function (r) {
      try {
        send_(SYNC_KEYS[k], r);
        sent++;
      } catch (err) {
        failed.push(SYNC_KEYS[k] + ' ' + r.getId() + '：' + err.message);
      }
    });
  });
  if (failed.length) {
    Logger.log('送れなかった答え ' + failed.length + ' 件（次の見直しでもう一度送る）\n' + failed.join('\n'));
    throw new Error('送れなかった答えがあります（' + failed.length + ' 件）');
  }
  p.setProperty('SYNC_SINCE', String(start));
  Logger.log('送った答え ' + sent + ' 件');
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
