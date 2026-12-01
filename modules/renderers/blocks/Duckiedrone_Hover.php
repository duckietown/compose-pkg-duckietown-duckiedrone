<?php

use \system\classes\Core;
use \system\classes\BlockRenderer;
use \system\packages\ros\ROS;

class Duckiedrone_Hover extends BlockRenderer {

    static protected $ICON = [
        "class" => "fa",
        "name" => "plane"
    ];

    static protected $ARGUMENTS = [
        "ros_hostname" => [
            "name" => "ROSbridge hostname",
            "type" => "text",
            "mandatory" => False,
            "default" => ""
        ],
        "controller" => [
            "name" => "Controller node (services takeoff, land, nudge_*)",
            "type" => "text",
            "mandatory" => True,
            "default" => "~/pid_controller_node"
        ],
        "state_topic" => [
            "name" => "State Topic",
            "type" => "text",
            "mandatory" => False,
            "default" => "/mavros/state"
        ],
        "altitude_topic" => [
            "name" => "Altitude Topic (arrows unlock above 10 cm)",
            "type" => "text",
            "mandatory" => False,
            "default" => "~/altitude_node/altitude"
        ]
    ];

    protected static function render($id, &$args) {
        $ros_hostname = ROS::sanitize_hostname($args['ros_hostname'] ?? null);
        $connected_evt = ROS::get_event(ROS::$ROSBRIDGE_CONNECTED, $ros_hostname);
        $signed_in = Core::isUserLoggedIn();
        $controller = rtrim($args['controller'], '/');
        $state_topic = $args['state_topic'] ?? '/mavros/state';
        $altitude_topic = $args['altitude_topic'] ?? '~/altitude_node/altitude';
        ?>
        <link rel="stylesheet" href="<?php echo Core::getCSSstylesheetURL('drone_mission.css', 'duckietown_duckiedrone') ?>">
        <div class="drone-hover">
            <div class="drone-hv-sec">
                <div class="drone-hv-head">Flight</div>
                <div class="drone-hv-flight">
                    <button type="button" class="drone-hv-fbtn" data-action="takeoff" disabled
                            title="Climb to the hover height and hold zero speed over the floor">TAKE OFF</button>
                    <button type="button" class="drone-hv-fbtn" data-action="land" disabled
                            title="Come down and stop the motors on the floor">LAND</button>
                </div>
            </div>
            <div class="drone-hv-sec">
                <div class="drone-hv-head">Move<span>15 cm a press</span></div>
                <div class="drone-hv-dpad">
                    <span></span>
                    <button type="button" class="drone-hv-nb" data-nudge="forward" disabled><i>&#9650;</i>FORWARD</button>
                    <span></span>
                    <button type="button" class="drone-hv-nb" data-nudge="left" disabled><i>&#9664;</i>LEFT</button>
                    <span></span>
                    <button type="button" class="drone-hv-nb" data-nudge="right" disabled><i>&#9654;</i>RIGHT</button>
                    <span></span>
                    <button type="button" class="drone-hv-nb" data-nudge="back" disabled><i>&#9660;</i>BACK</button>
                    <span></span>
                </div>
            </div>
            <div class="drone-hv-sec">
                <div class="drone-hv-head">Height<span>10 cm</span></div>
                <div class="drone-hv-height">
                    <button type="button" class="drone-hv-nb" data-nudge="up" disabled><i>&#9650;</i>UP</button>
                    <button type="button" class="drone-hv-nb" data-nudge="down" disabled><i>&#9660;</i>DOWN</button>
                </div>
            </div>
            <div class="drone-hv-sec drone-hv-says">
                <div class="drone-hv-head">Drone says</div>
                <div class="drone-hv-say" role="status" aria-live="polite">
                    <div class="drone-hv-now" id="hv_msg"></div>
                    <div class="drone-hv-why" id="hv_why"></div>
                </div>
            </div>
        </div>

        <script src="<?php echo Core::getJSscriptURL('rosdb.js', 'ros') ?>"></script>
        <script src="<?php echo Core::getJSscriptURL('drone_hover.js', 'duckietown_duckiedrone') ?>"></script>
        <script type="text/javascript">
            (function () {
            const root = '#<?php echo $id ?>';
            const signed_in = <?php echo $signed_in ? 'true' : 'false' ?>;
            const H_MIN = 40, H_MAX = 70, AIRBORNE = 0.10;
            let ros = null;
            let hv = {ready: false, armed: false, airborne: false, landing: false, target: null, busy_until: 0, running: null, holding: true};

            function $el(sel) { return $(root + ' ' + sel); }

            function say(now, why, bad) {
                $el('#hv_msg').text(now).toggleClass('is-bad', !!bad);
                $el('#hv_why').text(why || '');
            }

            function cm(text) {
                let m = /([0-9.]+) m\b/.exec(text || '');
                return m ? Math.round(parseFloat(m[1]) * 100) : null;
            }

            function secs(text) {
                let m = /, ([0-9.]+) s$/.exec(text || '');
                return m ? parseFloat(m[1]) : 0;
            }

            function render() {
                let busy = Date.now() < hv.busy_until;
                if (!busy && hv.running !== null) hv.running = null;
                if (!busy && !hv.holding) {
                    hv.holding = true;
                    if (hv.target === null) say('Holding.', 'Press an arrow to nudge it.');
                    else if (hv.target >= H_MAX) say('Already at the top: ' + hv.target + ' cm.', 'UP comes back after a DOWN.');
                    else if (hv.target <= H_MIN) say('Already at the bottom: ' + hv.target + ' cm.', 'DOWN comes back after an UP.');
                    else say('Holding at ' + hv.target + ' cm.', 'Press an arrow to nudge it.');
                }
                let can = signed_in && hv.ready && ros !== null;
                $el('.drone-hv-fbtn[data-action="takeoff"]').prop('disabled', !can);
                // LAND stays available while the controller runs, also when optical flow stopped
                $el('.drone-hv-fbtn[data-action="land"]').prop('disabled',
                    !(signed_in && ros !== null && (hv.ready || !!window.duckiedrone_hover_active)));
                $el('.drone-hv-nb').each(function () {
                    let d = $(this).data('nudge');
                    let off = !can || !hv.armed || !hv.airborne || hv.landing ||
                        (hv.target !== null && ((d === 'up' && hv.target >= H_MAX) || (d === 'down' && hv.target <= H_MIN)));
                    let run = hv.running === d;
                    $(this).toggleClass('is-off', off && !run).toggleClass('is-run', run)
                        .prop('disabled', off || busy);
                });
            }

            function idle() {
                hv.running = null;
                hv.busy_until = 0;
                hv.holding = true;
            }

            function at_rest() {
                if (!hv.armed) say('Ready: press ARM, then TAKE OFF.', 'Nudges work once it hovers.');
                else if (hv.airborne) say('Holding.', 'Press an arrow to nudge it.');
                else say('Armed.', 'Nudges work once it hovers.');
            }

            function on_flight(flight) {
                hv.ready = !!(flight && flight.ready);
                if (!hv.ready) idle();
                if (!signed_in) say('Sign in to fly.', '', true);
                else if (flight && flight.checking) say('Checking the controller...', 'LAND works if it is flying.');
                else if (flight && flight.degraded) say('Optical flow stopped: press LAND.', 'TAKE OFF and the arrows need optical flow.', true);
                else if (flight && flight.auto && !hv.ready) say('Starting optical flow and the controller...', '');
                else if (hv.ready) at_rest();
                render();
            }

            function on_reply(ok, text, action, raw) {
                if (ok && action === 'takeoff') {
                    hv.landing = false;
                    hv.holding = false;
                    hv.target = cm(raw);
                    hv.busy_until = Date.now() + secs(raw) * 1000;
                    say(text, 'Nudges work once it hovers.');
                } else if (ok && action === 'land') {
                    idle();
                    hv.landing = true;
                    say(text, '');
                } else if (ok && /^nudge_/.test(action || '')) {
                    hv.running = action.slice(6);
                    hv.holding = false;
                    if (hv.running === 'up' || hv.running === 'down') hv.target = cm(raw);
                    hv.busy_until = Date.now() + secs(raw) * 1000;
                    say(text, 'Other presses wait until it holds again.');
                } else if (!ok && /^(top|bottom): holding/.test(raw || '')) {
                    hv.target = cm(raw);
                    say(text, /^top/.test(raw) ? 'UP comes back after a DOWN.' : 'DOWN comes back after an UP.');
                } else {
                    say(text, '', !ok);
                }
                render();
            }

            $(document).on('duckiedrone-flight-mode', function (_, flight) { on_flight(flight); });
            $(document).on('duckiedrone-controller-reply', function (_, ok, text, action, raw) { on_reply(ok, text, action, raw); });
            setInterval(render, 250);

            $(document).on("<?php echo $connected_evt ?>", function () {
                ros = window.ros['<?php echo $ros_hostname ?>'];
                $el('.drone-hv-fbtn').off().click(function () {
                    DuckiedroneHover.call(ros, '<?php echo $controller ?>', $(this).data('action'), function () {});
                });
                $el('.drone-hv-nb').off().click(function () {
                    DuckiedroneHover.call(ros, '<?php echo $controller ?>', 'nudge_' + $(this).data('nudge'), function () {});
                });
                (new ROSLIB.Topic({
                    ros: ros,
                    name: '<?php echo $state_topic ?>',
                    messageType: 'mavros_msgs/State',
                    queue_size: 1,
                    throttle_rate: 200
                })).subscribe(function (m) {
                    let was = hv.armed;
                    hv.armed = m.armed;
                    if (!was && m.armed && hv.target === null && hv.ready) at_rest();
                    if (was && !m.armed) {
                        idle();
                        hv.landing = false;
                        hv.target = null;
                        if (hv.ready) at_rest();
                    }
                });
                (new ROSLIB.Topic({
                    ros: ros,
                    name: '<?php echo $altitude_topic ?>',
                    messageType: 'sensor_msgs/Range',
                    queue_size: 1,
                    throttle_rate: 200
                })).subscribe(function (m) { hv.airborne = m.range > AIRBORNE; });
                on_flight(window.duckiedrone_flight);
            });
            })();
        </script>

        <?php
        ROS::connect($ros_hostname);
    }
}
?>
