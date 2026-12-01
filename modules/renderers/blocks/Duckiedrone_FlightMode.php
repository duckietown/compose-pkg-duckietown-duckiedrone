<?php

use \system\classes\Core;
use \system\classes\BlockRenderer;
use \system\packages\ros\ROS;

class Duckiedrone_FlightMode extends BlockRenderer {

    static protected $ICON = [
        "class" => "fa",
        "name" => "exchange"
    ];

    static protected $ARGUMENTS = [
        "ros_hostname" => [
            "name" => "ROSbridge hostname",
            "type" => "text",
            "mandatory" => False,
            "default" => ""
        ],
        "containers" => [
            "name" => "Containers started by AUTO HOVER (comma separated, controller last)",
            "type" => "text",
            "mandatory" => True,
            "default" => "optical-flow,pid-controller"
        ],
        "state_topic" => [
            "name" => "State Topic",
            "type" => "text",
            "mandatory" => True,
            "default" => "/mavros/state"
        ],
        "set_mode_service" => [
            "name" => "Set Mode Service",
            "type" => "text",
            "mandatory" => True,
            "default" => "/mavros/set_mode"
        ],
        "link_topic" => [
            "name" => "Link heartbeat topic (the controller lands when it stops)",
            "type" => "text",
            "mandatory" => True,
            "default" => "/live_tap/link"
        ],
        "flow_heartbeat_topic" => [
            "name" => "Optical flow heartbeat topic",
            "type" => "text",
            "mandatory" => True,
            "default" => "~/optical_flow_node/heartbeat"
        ]
    ];

    protected static function render($id, &$args) {
        $ros_hostname = ROS::sanitize_hostname($args['ros_hostname'] ?? null);
        $connected_evt = ROS::get_event(ROS::$ROSBRIDGE_CONNECTED, $ros_hostname);
        $signed_in = Core::isUserLoggedIn();
        $containers = array_values(array_filter(array_map('trim', explode(',', $args['containers']))));
        $robot = preg_replace('/(\.local)?(:\d+)?$/', '', $_SERVER['HTTP_HOST'] ?? 'DUCKIEDRONE_NAME');
        ?>
        <link rel="stylesheet" href="<?php echo Core::getCSSstylesheetURL('drone_mission.css', 'duckietown_duckiedrone') ?>">
        <style type="text/css">
            #<?php echo $id ?> { height: 64px; }
            #<?php echo $id ?> .block_renderer_header { display: none; }
        </style>
        <div class="drone-fm">
            <span class="drone-fm-label">Flight mode</span>
            <div class="drone-fm-seg" role="group">
                <button type="button" class="drone-fm-opt" id="fm_manual" disabled
                        title="Fly by hand with the Remote Control joystick (PX4 STABILIZED)">
                    MANUAL FLIGHT<small id="fm_manual_sub"></small>
                </button>
                <button type="button" class="drone-fm-opt" id="fm_auto" disabled
                        title="Optical flow and the height controller fly the drone (PX4 OFFBOARD)">
                    AUTO HOVER<small id="fm_auto_sub"></small>
                </button>
            </div>
            <span class="drone-fm-msg" id="fm_msg"></span>
        </div>

        <script src="<?php echo Core::getJSscriptURL('rosdb.js', 'ros') ?>"></script>
        <script type="text/javascript">
            (function () {
            const fm = {
                root: '#<?php echo $id ?>',
                signed_in: <?php echo $signed_in ? 'true' : 'false' ?>,
                containers: <?php echo json_encode($containers) ?>,
                status: {},
                pending: null,
                start_t: null,
                error: '',
                armed: null,
                state_t: null,
                flow_t: null,
                shown: null,
                sent: null
            };
            const CONTROLLER = fm.containers[fm.containers.length - 1];
            const INSTALL_HINT = 'AUTO HOVER is not installed. On your computer run: ' +
                'dts stack up -H <?php echo htmlspecialchars($robot) ?> -d duckiedrone/optical_flow';
            let set_mode_srv = null;

            function $el(sel) { return $(fm.root + ' ' + sel); }

            function code_api(action, name, cb) {
                $.ajax({url: '/code/container/' + action + '/' + encodeURIComponent(name),
                        dataType: 'json', timeout: 30000})
                    .done(function (r) { cb(r.status === 'ok' ? (r.data || {}) : null, r.message); })
                    .fail(function (_, s) { cb(null, s); });
            }

            function poll() {
                fm.containers.forEach(function (name) {
                    // a failed request keeps the last known state: a code-api hiccup must not stop the link heartbeat
                    code_api('status', name, function (d) {
                        fm.status[name] = d ? d.status : (fm.status[name] === undefined ? 'UNKNOWN' : fm.status[name]);
                    });
                });
            }

            function controller_running() { return fm.status[CONTROLLER] === 'RUNNING'; }

            // stopped = confirmed not running; unknown (not asked yet, or code-api failing) counts as maybe flying
            function controller_stopped() {
                let s = fm.status[CONTROLLER];
                return s !== undefined && s !== 'RUNNING' && s !== 'UNKNOWN';
            }

            // only a tab that commanded the flight keeps it alive; survives a reload of the same tab
            function is_pilot() { return sessionStorage.getItem('duckiedrone_pilot') === '1'; }

            function any_running() {
                return fm.containers.some(function (n) { return fm.status[n] === 'RUNNING'; });
            }

            // armed is unknown until a fresh /mavros/state; unknown locks both switches
            function armed_known() { return fm.state_t !== null && Date.now() / 1000 - fm.state_t < 3.0; }

            function locked() { return !armed_known() || fm.armed; }

            function mode() {
                let s = fm.containers.map(function (n) { return fm.status[n]; });
                if (s.indexOf(undefined) >= 0) return 'checking';
                if (s.indexOf('NOTFOUND') >= 0) return 'not_installed';
                if (fm.pending) return fm.pending === 'start' ? 'starting' : 'stopping';
                // a running controller keeps the auto controls (LAND) even if optical flow stopped
                if (!s.every(function (x) { return x === 'RUNNING'; })) return controller_running() ? 'degraded' : 'manual';
                let fresh = fm.flow_t !== null && Date.now() / 1000 - fm.flow_t < 1.0;
                // armed with a stale flow heartbeat = flying without optical flow, not starting
                return fresh ? 'auto' : (fm.armed ? 'degraded' : 'starting');
            }

            function run_in_order(action, names, done) {
                if (names.length === 0) { done(null); return; }
                code_api(action, names[0], function (d, err) {
                    if (d === null) { done(names[0] + ': ' + err); return; }
                    run_in_order(action, names.slice(1), done);
                });
            }

            function switch_to(auto) {
                if (!fm.signed_in || locked() || fm.pending) return;
                // the controller starts last and stops first, so it lands while the flow still runs
                let names = auto ? fm.containers.slice() : fm.containers.slice().reverse();
                if (auto) sessionStorage.setItem('duckiedrone_pilot', '1');
                fm.pending = auto ? 'start' : 'stop';
                fm.start_t = Date.now() / 1000;
                fm.error = '';
                run_in_order(auto ? 'start' : 'stop', names, function (err) {
                    fm.pending = null;
                    poll();
                    if (!auto && !err) sessionStorage.removeItem('duckiedrone_pilot');
                    if (err) fm.error = 'Could not ' + (auto ? 'start' : 'stop') + ' AUTO HOVER: ' + err;
                    else if (!auto && !set_mode_srv)
                        fm.error = 'No ROS connection: set STABILIZED on the Arm / Disarm card.';
                    else if (!auto && fm.armed === false)
                        set_mode_srv.callService(new ROSLIB.ServiceRequest({base_mode: 0, custom_mode: 'STABILIZED'}),
                            function (r) { if (!r.mode_sent) fm.error = 'PX4 did not take STABILIZED: set it on the Arm / Disarm card.'; },
                            function (e) { fm.error = 'Could not set STABILIZED (' + e + '): set it on the Arm / Disarm card.'; });
                });
            }

            function show_cards(auto) {
                if (fm.shown === auto) return;
                fm.shown = auto;
                $('.mission-control-item[data-renderer="Duckiedrone_Control"]').toggle(!auto);
                $('.mission-control-item[data-renderer="Duckiedrone_Hover"]').toggle(auto);
                let grid = $(fm.root).closest('.mission-control-grid');
                if (grid.data('packery')) grid.packery();
            }

            function render() {
                let m = mode();
                let auto_side = ['starting', 'auto', 'degraded'].indexOf(m) >= 0 || (m === 'stopping' && controller_running());
                let lock = locked();
                let hold = !armed_known() ? 'waiting for the drone' : 'land and disarm to switch';
                let man = $el('#fm_manual'), aut = $el('#fm_auto');
                man.toggleClass('is-sel', !auto_side && m !== 'checking').toggleClass('is-locked', auto_side && lock);
                aut.toggleClass('is-sel', auto_side).toggleClass('is-locked', !auto_side && lock);
                let wait = fm.start_t === null ? '' : ' ' + Math.round(Date.now() / 1000 - fm.start_t) + ' s';
                $el('#fm_auto_sub').text(
                    m === 'not_installed' ? 'not installed' :
                    m === 'starting' ? 'starting...' + wait :
                    m === 'degraded' ? 'optical flow stopped' :
                    m === 'auto' ? (fm.armed ? '● armed' : '● ready') :
                    (!auto_side && lock ? hold : ''));
                $el('#fm_manual_sub').text(
                    m === 'stopping' ? 'stopping...' :
                    (auto_side && lock ? hold : ''));
                let busy = m === 'checking' || m === 'stopping';
                // MANUAL also stops a half-running stack (one container left over)
                man.prop('disabled', !fm.signed_in || !(auto_side || any_running()) || lock || fm.pending !== null);
                aut.prop('disabled', !fm.signed_in || auto_side || lock || busy || m === 'not_installed');
                $el('#fm_msg').text(!fm.signed_in ? 'Sign in to change the flight mode.' :
                    m === 'not_installed' ? INSTALL_HINT : fm.error).toggleClass('is-bad', !fm.signed_in || m === 'not_installed' || !!fm.error);
                // until the controller is confirmed stopped (e.g. reload mid flight), keep the hover controls
                // (LAND), keep the joystick paused and route Arm / Disarm through the controller
                let hover_side = auto_side || !controller_stopped();
                let checking = hover_side && !auto_side;
                show_cards(hover_side);
                if (window.duckiedrone_hover_active !== hover_side) {
                    window.duckiedrone_hover_active = hover_side;
                    $(document).trigger('duckiedrone-hover-mode', [hover_side]);
                }
                let state = (hover_side ? 'auto' : 'manual') + (m === 'auto' ? ':ready' : '') +
                    (m === 'degraded' ? ':degraded' : '') + (checking ? ':checking' : '');
                if (fm.sent !== state) {
                    fm.sent = state;
                    window.duckiedrone_flight = {auto: hover_side, ready: m === 'auto', degraded: m === 'degraded', checking: checking};
                    $(document).trigger('duckiedrone-flight-mode', [window.duckiedrone_flight]);
                }
            }

            $el('#fm_manual').off().click(function () { switch_to(false); });
            $el('#fm_auto').off().click(function () { switch_to(true); });
            $(document).ready(function () { show_cards(false); });
            poll();
            setInterval(poll, 2000);
            setInterval(render, 250);

            $(document).on("<?php echo $connected_evt ?>", function () {
                let ros = window.ros['<?php echo $ros_hostname ?>'];
                set_mode_srv = new ROSLIB.Service({
                    ros: ros,
                    name: '<?php echo $args['set_mode_service'] ?>',
                    serviceType: 'mavros_msgs/SetMode'
                });

                // while the controller runs, it lands when this heartbeat stops for 2 s (tab closed);
                // passive tabs (never sent a flight command) do not send it, so they cannot keep a flight alive
                let link = new ROSLIB.Topic({
                    ros: ros,
                    name: '<?php echo $args['link_topic'] ?>',
                    messageType: 'std_msgs/Empty'
                });
                setInterval(function () {
                    if (fm.signed_in && controller_running() && is_pilot()) link.publish(new ROSLIB.Message({}));
                }, 200);

                (new ROSLIB.Topic({
                    ros: ros,
                    name: '<?php echo $args['state_topic'] ?>',
                    messageType: 'mavros_msgs/State',
                    queue_size: 1,
                    throttle_rate: 200
                })).subscribe(function (m) { fm.armed = m.armed; fm.state_t = Date.now() / 1000; });

                (new ROSLIB.Topic({
                    ros: ros,
                    name: '<?php echo $args['flow_heartbeat_topic'] ?>',
                    messageType: 'std_msgs/Empty',
                    queue_size: 1,
                    throttle_rate: 200
                })).subscribe(function () { fm.flow_t = Date.now() / 1000; });
            });
            })();
        </script>

        <?php
        ROS::connect($ros_hostname);
    }
}
?>
