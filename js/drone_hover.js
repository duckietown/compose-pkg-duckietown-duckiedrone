// Calls to the Duckiedrone hover controller (pid_controller_node) and its answers in plain words.
// Shared by the Flight Mode bar, the Arm / Disarm card and the Auto Hover card.
window.DuckiedroneHover = window.DuckiedroneHover || (function () {

    function cm(m) { return Math.round(parseFloat(m) * 100) + ' cm'; }

    const PLAIN = [
        [/^climbing to ([0-9.]+) m, xy on/, function (m) { return 'Taking off to ' + cm(m[1]) + ', holding position.'; }],
        [/^climbing to ([0-9.]+) m/, function (m) { return 'Taking off to ' + cm(m[1]) + '.'; }],
        [/^nudge (forward|back|left|right) ([0-9.]+) m/, function (m) {
            return 'Moving ' + (m[1] === 'back' ? 'back' : m[1] === 'forward' ? 'forward' : 'to the ' + m[1]) +
                ' ' + cm(m[2]) + '.';
        }],
        [/^nudge (up|down) to ([0-9.]+) m/, function (m) { return 'Going ' + m[1] + ' to ' + cm(m[2]) + '.'; }],
        [/^top: holding ([0-9.]+) m/, function (m) { return 'Already at the top: ' + cm(m[1]) + '.'; }],
        [/^bottom: holding ([0-9.]+) m/, function (m) { return 'Already at the bottom: ' + cm(m[1]) + '.'; }],
        [/^busy/, function () { return 'Wait: the drone is still moving.'; }],
        [/^no flow:/, function () { return 'Cannot move: optical flow has no speed reading.'; }],
        [/^not hovering/, function () { return 'Nudges work once it hovers.'; }],
        [/^velocity control is off/, function () { return 'Cannot move: position hold is off.'; }],
        [/^not armed in OFFBOARD/, function () { return 'Cannot take off: press ARM first.'; }],
        [/^already (fly|land|failsafe)/, function () { return 'Cannot take off: already in the air.'; }],
        [/^no fresh height/, function () { return 'Cannot take off: no height reading yet.'; }],
        [/^height ([0-9.]+) m: takeoff only from the floor/,
            function (m) { return 'Cannot take off: the drone is not on the floor (' + m[1] + ' m).'; }],
        [/^no flow heartbeats/, function () { return 'Cannot take off: optical flow is not running yet.'; }],
        [/^height lost: failsafe descent continues/,
            function () { return 'Height reading lost: the drone is already coming down.'; }],
        [/^landing/, function () { return 'Landing.'; }],
        [/^OFFBOARD \+ arm requested/, function () { return 'Arming.'; }],
        [/^already armed/, function () { return 'Already armed.'; }],
        [/^disarm requested/, function () { return 'Disarming.'; }],
        [/^(fly|land|failsafe): use LAND/, function () { return 'Cannot disarm in the air: press LAND, or KILL in an emergency.'; }]
    ];

    function plain(text) {
        for (let i = 0; i < PLAIN.length; i++) {
            let m = PLAIN[i][0].exec(text || '');
            if (m) return PLAIN[i][1](m);
        }
        return text;
    }

    // action: arm, takeoff, land, disarm, nudge_<forward|back|left|right|up|down>. done(ok, plain_text)
    function call(ros, controller, action, done) {
        // this tab now flies the drone: it sends the link heartbeat (Flight Mode bar)
        sessionStorage.setItem('duckiedrone_pilot', '1');
        let srv = new ROSLIB.Service({
            ros: ros,
            name: controller + '/' + action,
            serviceType: 'std_srvs/Trigger'
        });
        srv.callService(new ROSLIB.ServiceRequest({}), function (r) {
            let text = plain(r.message);
            $(document).trigger('duckiedrone-controller-reply', [r.success, text, action, r.message]);
            done(r.success, text);
        }, function () {
            let text = 'No answer from the controller. Is AUTO HOVER still starting?';
            $(document).trigger('duckiedrone-controller-reply', [false, text, action, '']);
            done(false, text);
        });
    }

    return {plain: plain, call: call};
})();
