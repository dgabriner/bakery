<?php
define('ACCESS_ALLOWED', true);
require_once 'includes/config.php';
require_once 'includes/database.php';

$page_title = bakery_t('page.call_headquarters');

require_once 'includes/header.php';
require_once 'includes/nav.php';
?>

<style>
.call-container {
    max-width: 600px;
    margin: 0 auto;
    padding: 40px 20px;
    text-align: center;
}

.page-header {
    background: linear-gradient(135deg, #1f8ae0 0%, #8c5129 100%);
    color: white;
    padding: 40px;
    border-radius: 20px;
    margin-bottom: 40px;
    box-shadow: 0 10px 30px rgba(0,0,0,0.1);
}

.page-header h1 {
    margin: 0 0 15px 0;
    font-size: 2.5rem;
    font-weight: 600;
}

.page-header p {
    margin: 0;
    font-size: 1.2rem;
    opacity: 0.9;
}

.headquarters-info {
    background: white;
    padding: 30px;
    border-radius: 15px;
    box-shadow: 0 6px 25px rgba(0,0,0,0.08);
    margin-bottom: 30px;
}

.phone-number {
    font-size: 2.2rem;
    font-weight: bold;
    color: #513628;
    margin: 20px 0 30px 0;
    letter-spacing: 2px;
    font-family: 'Courier New', monospace;
}

.call-options {
    margin: 20px 0;
}

.call-option-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
    gap: 15px;
    max-width: 600px;
    margin: 0 auto;
}

.call-button {
    color: white;
    border: none;
    padding: 18px 25px;
    font-size: 1.1rem;
    font-weight: 600;
    border-radius: 12px;
    cursor: pointer;
    transition: all 0.3s ease;
    text-decoration: none;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 10px;
    flex-direction: column;
    min-height: 80px;
}

.call-button.phone-call {
    background: linear-gradient(135deg, #28a562 0%, #20cb70 100%);
    box-shadow: 0 6px 20px rgba(40, 165, 98, 0.3);
}

.call-button.video-call {
    background: linear-gradient(135deg, #0081ea 0%, #005aa3 100%);
    box-shadow: 0 6px 20px rgba(0, 129, 234, 0.3);
}

.call-button.voice-call {
    background: linear-gradient(135deg, #8a4f28 0%, #6d402a 100%);
    box-shadow: 0 6px 20px rgba(138, 79, 40, 0.3);
}

.call-button:hover {
    transform: translateY(-3px);
    color: white;
    text-decoration: none;
}

.call-button.phone-call:hover {
    box-shadow: 0 10px 30px rgba(40, 165, 98, 0.4);
    background: linear-gradient(135deg, #218650 0%, #1aab5e 100%);
}

.call-button.video-call:hover {
    box-shadow: 0 10px 30px rgba(0, 129, 234, 0.4);
    background: linear-gradient(135deg, #005aa3 0%, #004379 100%);
}

.call-button.voice-call:hover {
    box-shadow: 0 10px 30px rgba(138, 79, 40, 0.4);
    background: linear-gradient(135deg, #6d402a 0%, #5b3523 100%);
}

.call-button:active {
    transform: translateY(-1px);
}

.call-icon {
    font-size: 1.6rem;
    animation: pulse 2s infinite;
}

@keyframes pulse {
    0% { transform: scale(1); }
    50% { transform: scale(1.1); }
    100% { transform: scale(1); }
}

.contact-info {
    background: #fbf8f4;
    padding: 25px;
    border-radius: 12px;
    margin-top: 30px;
    border-left: 4px solid #0081ea;
}

.contact-info h3 {
    margin: 0 0 15px 0;
    color: #513628;
    font-size: 1.3rem;
}

.contact-detail {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 10px;
    margin: 10px 0;
    font-size: 1rem;
    color: #584e45;
}

.detail-icon {
    font-size: 1.2rem;
    color: #0081ea;
    width: 20px;
    text-align: center;
}

.quick-actions {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 20px;
    margin-top: 30px;
}

.action-card {
    display: block;
    background: white;
    padding: 25px;
    border-radius: 12px;
    box-shadow: 0 4px 15px rgba(0,0,0,0.05);
    transition: all 0.3s ease;
    border: 2px solid transparent;
    color: inherit;
    text-decoration: none;
    -webkit-tap-highlight-color: rgba(40, 165, 98, 0.15);
}

/* Each card calls the office. Hover lift only where a mouse can hover:
   on a phone the hover look stuck after a tap. */
@media (hover: hover) {
    .action-card:hover {
        transform: translateY(-3px);
        border-color: #28a562;
        box-shadow: 0 8px 25px rgba(40, 165, 98, 0.15);
    }
}

.action-card:active {
    border-color: #28a562;
}

.action-card-call {
    display: inline-block;
    margin-top: 10px;
    color: #1d7f4a;
    font-weight: 700;
}

.action-card h4 {
    margin: 0 0 10px 0;
    color: #513628;
    font-size: 1.1rem;
}

.action-card p {
    margin: 0;
    color: #807165;
    font-size: 0.9rem;
    line-height: 1.4;
}

.device-note {
    background: #e3f6ec;
    border: 1px solid #b9e9cf;
    border-radius: 8px;
    padding: 15px;
    margin-top: 20px;
    font-size: 0.9rem;
    color: #713f26;
}

.device-note strong {
    color: #603620;
}

@media (max-width: 768px) {
    .call-container {
        padding: 20px 15px;
    }
    
    .page-header {
        padding: 30px 20px;
    }
    
    .page-header h1 {
        font-size: 2rem;
    }
    
    .phone-number {
        font-size: 1.8rem;
        letter-spacing: 1px;
    }
    
    .call-button {
        padding: 18px 40px;
        font-size: 1.2rem;
    }
    
    .headquarters-info {
        padding: 25px 20px;
    }
    
    .quick-actions {
        grid-template-columns: 1fr;
    }
}

@media (max-width: 480px) {
    .phone-number {
        font-size: 1.5rem;
        word-break: break-all;
    }
    
    .call-button {
        padding: 15px 30px;
        font-size: 1.1rem;
        flex-direction: column;
        gap: 8px;
    }
    
    .contact-detail {
        flex-direction: column;
        gap: 5px;
        text-align: center;
    }
}

/* WebRTC Call Modal */
.call-modal {
    display: none;
    position: fixed;
    z-index: 2000;
    left: 0;
    top: 0;
    width: 100%;
    height: 100%;
    background-color: rgba(0,0,0,0.8);
    backdrop-filter: blur(5px);
}

.call-modal-content {
    background: linear-gradient(135deg, #513628 0%, #60402f 100%);
    margin: 5% auto;
    padding: 0;
    border-radius: 20px;
    width: 90%;
    max-width: 800px;
    height: 80vh;
    box-shadow: 0 20px 60px rgba(0,0,0,0.5);
    overflow: hidden;
    position: relative;
}

.call-header {
    background: rgba(0,0,0,0.2);
    padding: 20px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    color: white;
}

.call-title {
    font-size: 1.3rem;
    font-weight: 600;
    margin: 0;
}

.call-status {
    font-size: 0.9rem;
    opacity: 0.8;
    margin: 5px 0 0 0;
}

.close-call {
    background: #da3b2c;
    color: white;
    border: none;
    padding: 10px 15px;
    border-radius: 8px;
    cursor: pointer;
    font-size: 0.9rem;
    font-weight: 600;
    transition: all 0.3s ease;
}

.close-call:hover {
    background: #c22f22;
    transform: scale(1.05);
}

.call-content {
    padding: 30px;
    text-align: center;
    color: white;
    height: calc(100% - 80px);
    display: flex;
    flex-direction: column;
    justify-content: center;
    align-items: center;
}

.call-avatar {
    width: 120px;
    height: 120px;
    border-radius: 50%;
    background: linear-gradient(135deg, #1f8ae0 0%, #8c5129 100%);
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 3rem;
    margin-bottom: 20px;
    animation: pulse-call 2s infinite;
}

@keyframes pulse-call {
    0% { transform: scale(1); box-shadow: 0 0 0 0 rgba(31, 138, 224, 0.7); }
    70% { transform: scale(1.05); box-shadow: 0 0 0 20px rgba(31, 138, 224, 0); }
    100% { transform: scale(1); box-shadow: 0 0 0 0 rgba(31, 138, 224, 0); }
}

.call-info h3 {
    margin: 0 0 10px 0;
    font-size: 1.5rem;
}

.call-info p {
    margin: 0 0 30px 0;
    opacity: 0.8;
}

.call-controls {
    display: flex;
    gap: 20px;
    justify-content: center;
    margin-top: 30px;
}

.call-control-btn {
    width: 60px;
    height: 60px;
    border-radius: 50%;
    border: none;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 1.5rem;
    transition: all 0.3s ease;
}

.call-control-btn.mute {
    background: #807165;
    color: white;
}

.call-control-btn.mute:hover {
    background: #6b5f54;
}

.call-control-btn.mute.active {
    background: #da3b2c;
}

.call-control-btn.video {
    background: #0081ea;
    color: white;
}

.call-control-btn.video:hover {
    background: #005aa3;
}

.call-control-btn.video.active {
    background: #da3b2c;
}

.call-control-btn.end {
    background: #da3b2c;
    color: white;
}

.call-control-btn.end:hover {
    background: #c22f22;
    transform: scale(1.1);
}

.webrtc-setup {
    background: #e3f6ec;
    border: 1px solid #b9e9cf;
    border-radius: 12px;
    padding: 20px;
    margin-top: 30px;
    text-align: left;
}

.webrtc-setup h4 {
    margin: 0 0 15px 0;
    color: #713f26;
    font-size: 1.1rem;
}

.webrtc-setup p {
    margin: 10px 0;
    color: #713f26;
    font-size: 0.9rem;
    line-height: 1.4;
}

.webrtc-setup .step {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    margin: 10px 0;
}

.webrtc-setup .step-number {
    background: #0081ea;
    color: white;
    width: 20px;
    height: 20px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 0.8rem;
    font-weight: bold;
    flex-shrink: 0;
    margin-top: 2px;
}

.jitsi-container {
    width: 100%;
    height: 400px;
    border-radius: 12px;
    overflow: hidden;
    margin: 20px 0;
}

#jitsi-meet {
    width: 100%;
    height: 100%;
    border: none;
}
</style>

<div class="call-container">
    <div class="page-header">
        <h1>📞 <?php bakery_te('page.call_headquarters'); ?></h1>
        <p><?php bakery_te('hq.lead'); ?></p>
        <?php
        // Browser video/voice rooms are not watched by the office, so a
        // driver who started one waited for nobody. Staff keep them.
        $hqShowWebCalls = bakery_user_has_role(['administrator', 'manager']);
        ?>
        <?php if (bakery_user_has_role('administrator')): ?>
        <button type="button" id="hqDebugBtn" onclick="testFunction()" style="background: #f79758; color: white; border: none; padding: 8px 16px; border-radius: 4px; margin: 10px 0; cursor: pointer; font-size: 0.9rem;">
            <?php bakery_te('hq.debug_test'); ?>
        </button>
        <?php endif; ?>
    </div>
    
    <div class="headquarters-info">
        <h2 style="margin: 0 0 10px 0; color: #513628;"><?php bakery_te('hq.phone_heading'); ?></h2>
        <div class="phone-number">(415) 509-1210</div>
        
        <div class="call-options">
            <div class="call-option-grid">
                <a href="tel:+14155091210" class="call-button phone-call">
                    <span class="call-icon">📞</span>
                    <span><?php bakery_te('hq.phone_call'); ?></span>
                </a>
                
                <?php if ($hqShowWebCalls): ?>
                <button onclick="startVideoCall()" class="call-button video-call" id="videoCallBtn">
                    <span class="call-icon">📹</span>
                    <span><?php bakery_te('hq.video_call'); ?></span>
                </button>
                
                <button onclick="startVoiceCall()" class="call-button voice-call" id="voiceCallBtn">
                    <span class="call-icon">🎤</span>
                    <span><?php bakery_te('hq.voice_call'); ?></span>
                </button>
                <?php endif; ?>
            </div>
        </div>
        
        <div class="device-note">
            <strong><?php bakery_te('hq.call_options'); ?></strong><br>
            • <strong><?php bakery_te('hq.phone_call'); ?>:</strong> <?php bakery_te('hq.phone_call_help'); ?><?php if ($hqShowWebCalls): ?><br>
            • <strong><?php bakery_te('hq.video_call'); ?>:</strong> <?php bakery_te('hq.video_call_help'); ?><br>
            • <strong><?php bakery_te('hq.voice_call'); ?>:</strong> <?php bakery_te('hq.voice_call_help'); ?><?php endif; ?>
        </div>
        
        <?php if ($hqShowWebCalls): ?>
        <div class="webrtc-setup">
            <h4><?php bakery_te('hq.browser_title'); ?></h4>
            <p><strong><?php bakery_te('hq.browser_lead'); ?></strong></p>
            
            <div class="step">
                <span class="step-number">1</span>
                <span><?php bakery_te('hq.browser_step1'); ?></span>
            </div>
            <div class="step">
                <span class="step-number">2</span>
                <span><?php bakery_te('hq.browser_step2'); ?></span>
            </div>
            <div class="step">
                <span class="step-number">3</span>
                <span><?php bakery_te('hq.browser_step3'); ?></span>
            </div>
            <div class="step">
                <span class="step-number">4</span>
                <span><?php bakery_te('hq.browser_step4'); ?></span>
            </div>
            
            <p><?php bakery_te('hq.browser_benefits'); ?></p>
        </div>
        <?php endif; ?>
    </div>
    
    <div class="contact-info">
        <h3><?php bakery_te('hq.contact_heading'); ?></h3>
        <div class="contact-detail">
            <span class="detail-icon">🏢</span>
            <span><?php bakery_te('hq.contact_place'); ?></span>
        </div>
        <div class="contact-detail">
            <span class="detail-icon">📞</span>
            <span>(415) 509-1210</span>
        </div>
        <div class="contact-detail">
            <span class="detail-icon">🕒</span>
            <span><?php bakery_te('hq.contact_hours'); ?></span>
        </div>
    </div>
    
    <div class="quick-actions">
        <a class="action-card" href="tel:+14155091210">
            <h4><?php bakery_te('hq.card_emergency_title'); ?></h4>
            <p><?php bakery_te('hq.card_emergency_body'); ?></p>
            <span class="action-card-call">&#128222; <?php bakery_te('hq.phone_call'); ?></span>
        </a>
        
        <a class="action-card" href="tel:+14155091210">
            <h4><?php bakery_te('hq.card_support_title'); ?></h4>
            <p><?php bakery_te('hq.card_support_body'); ?></p>
            <span class="action-card-call">&#128222; <?php bakery_te('hq.phone_call'); ?></span>
        </a>
        
        <a class="action-card" href="tel:+14155091210">
            <h4><?php bakery_te('hq.card_reporting_title'); ?></h4>
            <p><?php bakery_te('hq.card_reporting_body'); ?></p>
            <span class="action-card-call">&#128222; <?php bakery_te('hq.phone_call'); ?></span>
        </a>
        
        <a class="action-card" href="tel:+14155091210">
            <h4><?php bakery_te('hq.card_admin_title'); ?></h4>
            <p><?php bakery_te('hq.card_admin_body'); ?></p>
            <span class="action-card-call">&#128222; <?php bakery_te('hq.phone_call'); ?></span>
        </a>
    </div>
</div>

<!-- WebRTC Call Modal -->
<div id="callModal" class="call-modal">
    <div class="call-modal-content">
        <div class="call-header">
            <div>
                <h3 class="call-title" id="callTitle"><?php bakery_te('hq.call_connecting'); ?></h3>
                <p class="call-status" id="callStatus"><?php bakery_te('hq.call_initializing'); ?></p>
            </div>
            <button class="close-call" onclick="endCall()"><?php bakery_te('hq.call_end'); ?></button>
        </div>
        <div class="call-content" id="callContent">
            <div class="call-avatar">🏢</div>
            <div class="call-info">
                <h3><?php bakery_te('hq.contact_place'); ?></h3>
                <p>(415) 509-1210</p>
                <p id="callInstructions"><?php bakery_te('hq.call_room_setup'); ?></p>
            </div>
            <div class="jitsi-container" id="jitsiContainer" style="display: none;">
                <div id="jitsi-meet"></div>
            </div>
        </div>
    </div>
</div>

<script>
var hqCopy = <?php echo json_encode([
    'connecting' => bakery_t('hq.call_connecting'),
    'initializing' => bakery_t('hq.call_initializing'),
    'room_setup' => bakery_t('hq.call_room_setup'),
    'video_title' => bakery_t('hq.call_video_title'),
    'voice_title' => bakery_t('hq.call_voice_title'),
    'alt_status' => bakery_t('hq.call_alt_status'),
    'setup_status' => bakery_t('hq.call_setup_status'),
    'preparing' => bakery_t('hq.call_preparing'),
    'next' => bakery_t('hq.call_next'),
    'next_1' => bakery_t('hq.call_next_1'),
    'next_2' => bakery_t('hq.call_next_2'),
    'next_3' => bakery_t('hq.call_next_3'),
    'secure' => bakery_t('hq.call_secure'),
    'ready' => bakery_t('hq.call_ready'),
    'send_link' => bakery_t('hq.call_send_link'),
    'or_phone' => bakery_t('hq.call_or_phone'),
    'any_device' => bakery_t('hq.call_any_device'),
    'connected' => bakery_t('hq.call_connected'),
    'joined' => bakery_t('hq.call_joined'),
    'in_progress' => bakery_t('hq.call_in_progress'),
    'left' => bakery_t('hq.call_left'),
    'copy_link' => bakery_t('hq.copy_link'),
    'copied' => bakery_t('hq.copied'),
    'call_hq' => bakery_t('hq.call_hq'),
    'open_meeting' => bakery_t('hq.open_meeting'),
    'quick_options' => bakery_t('hq.quick_options'),
    'option_phone' => bakery_t('hq.option_phone'),
    'option_web' => bakery_t('hq.option_web'),
    'option_other' => bakery_t('hq.option_other'),
    'copy_failed' => bakery_t('hq.copy_failed'),
    'whatsapp' => bakery_t('hq.whatsapp_message'),
    'field_team' => bakery_t('hq.field_team'),
    'phone_call' => bakery_t('hq.phone_call'),
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;
function hqT(key) {
    return Object.prototype.hasOwnProperty.call(hqCopy, key) ? hqCopy[key] : '';
}
let jitsiApi = null;
let currentCallType = null;

// Load Jitsi Meet API dynamically with error handling
function loadJitsiAPI() {
    return new Promise((resolve, reject) => {
        if (window.JitsiMeetExternalAPI) {
            resolve();
            return;
        }
        
        const script = document.createElement('script');
        script.src = 'https://meet.jit.si/external_api.js';
        script.onload = () => {
            console.log('Jitsi API loaded successfully');
            resolve();
        };
        script.onerror = (error) => {
            console.error('Failed to load Jitsi API:', error);
            reject(error);
        };
        document.head.appendChild(script);
    });
}

document.addEventListener('DOMContentLoaded', function() {
    console.log('DOM loaded, setting up call buttons');
    
    const callButtons = document.querySelectorAll('.call-button');
    console.log('Found', callButtons.length, 'call buttons');
    
    // Add click analytics/feedback for all call buttons
    callButtons.forEach(button => {
        console.log('Setting up button:', button.id || button.className);
        
        button.addEventListener('click', function() {
            console.log('Button clicked:', this.id || this.className);
            // Visual feedback
            this.style.transform = 'scale(0.95)';
            setTimeout(() => {
                this.style.transform = '';
            }, 150);
        });
        
        // Add keyboard support for accessibility
        button.addEventListener('keydown', function(e) {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                this.click();
            }
        });
    });
    
    // Add direct event listeners for debugging
    const videoBtn = document.getElementById('videoCallBtn');
    const voiceBtn = document.getElementById('voiceCallBtn');
    
    if (videoBtn) {
        console.log('Video call button found');
        videoBtn.addEventListener('click', function(e) {
            console.log('Video button clicked directly');
            e.preventDefault();
            startVideoCall();
        });
    }
    
    if (voiceBtn) {
        console.log('Voice call button found');
        voiceBtn.addEventListener('click', function(e) {
            console.log('Voice button clicked directly');
            e.preventDefault();
            startVoiceCall();
        });
    }
});

async function startVideoCall() {
    console.log('Video call button clicked');
    currentCallType = 'video';
    
    try {
        await loadJitsiAPI();
        initializeCall(true, true); // video: true, audio: true
    } catch (error) {
        console.error('Error starting video call:', error);
        showSimpleCallInterface('video');
    }
}

async function startVoiceCall() {
    console.log('Voice call button clicked');
    currentCallType = 'voice';
    
    try {
        await loadJitsiAPI();
        initializeCall(false, true); // video: false, audio: true
    } catch (error) {
        console.error('Error starting voice call:', error);
        showSimpleCallInterface('voice');
    }
}

function showSimpleCallInterface(type) {
    // Fallback to a simple interface if Jitsi fails
    document.getElementById('callModal').style.display = 'block';
    
    const callTitle = document.getElementById('callTitle');
    const callStatus = document.getElementById('callStatus');
    const callInstructions = document.getElementById('callInstructions');
    
    callTitle.textContent = type === 'video' ? hqT('video_title') : hqT('voice_title');
    callStatus.textContent = hqT('alt_status');
    
    const roomName = 'bakery-hq-' + Date.now();
    const meetingLink = `https://meet.jit.si/${roomName}`;
    
    callInstructions.innerHTML = `
        <strong>${hqT('quick_options')}</strong><br><br>
        
        <div style="background: rgba(255,255,255,0.1); padding: 15px; border-radius: 8px; margin: 15px 0;">
            <strong>${hqT('option_phone')}</strong><br>
            <button onclick="window.open('tel:+14155091210')" style="background: #28a562; color: white; border: none; padding: 12px 20px; border-radius: 6px; cursor: pointer; margin: 10px 0; font-size: 1rem;">
                ${hqT('call_hq')}
            </button>
        </div>
        
        <div style="background: rgba(255,255,255,0.1); padding: 15px; border-radius: 8px; margin: 15px 0;">
            <strong>${hqT('option_web')}</strong><br>
            ${hqT('send_link')}<br>
            <div style="background: rgba(0,0,0,0.3); padding: 10px; border-radius: 4px; margin: 10px 0; font-family: monospace; word-break: break-all; font-size: 0.9rem;">
                ${meetingLink}
            </div>
            <button onclick="copyToClipboard('${meetingLink}')" style="background: #0081ea; color: white; border: none; padding: 8px 16px; border-radius: 4px; cursor: pointer; margin: 5px;">
                ${hqT('copy_link')}
            </button>
            <button onclick="window.open('${meetingLink}', '_blank')" style="background: #8a4f28; color: white; border: none; padding: 8px 16px; border-radius: 4px; cursor: pointer; margin: 5px;">
                ${hqT('open_meeting')}
            </button>
        </div>
        
        <div style="background: rgba(255,255,255,0.1); padding: 15px; border-radius: 8px; margin: 15px 0;">
            <strong>${hqT('option_other')}</strong><br>
            <button onclick="openWhatsApp()" style="background: #25d276; color: white; border: none; padding: 8px 16px; border-radius: 4px; cursor: pointer; margin: 5px;">
                WhatsApp
            </button>
            <button onclick="openFaceTime()" style="background: #0080e8; color: white; border: none; padding: 8px 16px; border-radius: 4px; cursor: pointer; margin: 5px;">
                FaceTime
            </button>
        </div>
    `;
}

function initializeCall(videoEnabled, audioEnabled) {
    console.log('Initializing call with video:', videoEnabled, 'audio:', audioEnabled);
    
    // Check if we have the Jitsi API
    if (!window.JitsiMeetExternalAPI) {
        console.error('Jitsi API not available');
        showSimpleCallInterface(videoEnabled ? 'video' : 'voice');
        return;
    }
    
    // Show the call modal
    document.getElementById('callModal').style.display = 'block';
    
    // Update UI
    const callTitle = document.getElementById('callTitle');
    const callStatus = document.getElementById('callStatus');
    const callInstructions = document.getElementById('callInstructions');
    
    callTitle.textContent = videoEnabled ? hqT('video_title') : hqT('voice_title');
    callStatus.textContent = hqT('setup_status');
    callInstructions.innerHTML = `
        <strong>${hqT('preparing')}</strong><br><br>
        <strong>${hqT('next')}</strong><br>
        1. ${hqT('next_1')}<br>
        2. ${hqT('next_2')}<br>
        3. ${hqT('next_3')}<br><br>
        ${hqT('secure')}
    `;
    
    // Generate a unique room name for this call
    const roomName = 'bakery-hq-call-' + Date.now();
    console.log('Generated room name:', roomName);
    
    // Configure Jitsi Meet
    const options = {
        roomName: roomName,
        width: '100%',
        height: '100%',
        parentNode: document.getElementById('jitsi-meet'),
        configOverwrite: {
            startWithAudioMuted: !audioEnabled,
            startWithVideoMuted: !videoEnabled,
            enableWelcomePage: false,
            enableClosePage: false,
            prejoinPageEnabled: false,
            disableInviteFunctions: false,
            startAudioOnly: !videoEnabled,
            enableLayerSuspension: true,
            hideConferenceTimer: false,
            enableNoAudioDetection: true,
            enableNoiseCancellation: true,
            disableAP: false,
            liveStreamingEnabled: false,
            recordingEnabled: false,
            fileRecordingsEnabled: false,
            localRecording: {
                enabled: false
            }
        },
        interfaceConfigOverwrite: {
            TOOLBAR_BUTTONS: videoEnabled ? [
                'microphone', 'camera', 'hangup', 'chat', 'settings',
                'raisehand', 'videoquality', 'filmstrip', 'invite',
                'feedback', 'stats', 'shortcuts', 'tileview', 'download'
            ] : [
                'microphone', 'hangup', 'chat', 'settings',
                'raisehand', 'invite', 'feedback', 'stats', 'shortcuts'
            ],
            SETTINGS_SECTIONS: ['devices', 'language', 'moderator', 'profile', 'calendar'],
            SHOW_JITSI_WATERMARK: false,
            SHOW_WATERMARK_FOR_GUESTS: false,
            SHOW_BRAND_WATERMARK: false,
            BRAND_WATERMARK_LINK: '',
            DEFAULT_BACKGROUND: '#2c3e50',
            DISABLE_VIDEO_BACKGROUND: false,
            INITIAL_TOOLBAR_TIMEOUT: 20000,
            TOOLBAR_TIMEOUT: 4000,
            TOOLBAR_ALWAYS_VISIBLE: false,
            DEFAULT_LOGO_URL: '',
            DEFAULT_WELCOME_PAGE_LOGO_URL: ''
        },
        userInfo: {
            displayName: hqT('field_team')
        }
    };
    
    // Initialize Jitsi Meet
    jitsiApi = new JitsiMeetExternalAPI('meet.jit.si', options);
    
    // Set up event listeners
    jitsiApi.addEventListener('videoConferenceJoined', function(participant) {
        callStatus.textContent = hqT('connected');
        document.getElementById('jitsiContainer').style.display = 'block';
        
        // Generate shareable link
        const meetingLink = `https://meet.jit.si/${roomName}`;
        callInstructions.innerHTML = `
            <strong>${hqT('ready')}</strong><br><br>
            <strong>${hqT('send_link')}</strong><br>
            <div style="background: rgba(255,255,255,0.1); padding: 10px; border-radius: 8px; margin: 10px 0; font-family: monospace; word-break: break-all;">
                ${meetingLink}
            </div>
            ${hqT('or_phone')}<br>
            <strong>${roomName}</strong><br><br>
            ${hqT('any_device')}
        `;
        
        // Add copy link functionality
        const copyButton = document.createElement('button');
        copyButton.textContent = hqT('copy_link');
        copyButton.style.cssText = `
            background: #007bff; color: white; border: none; padding: 8px 16px;
            border-radius: 6px; cursor: pointer; margin: 10px 5px; font-size: 0.9rem;
        `;
        copyButton.onclick = function() {
            navigator.clipboard.writeText(meetingLink).then(() => {
                copyButton.textContent = hqT('copied');
                setTimeout(() => {
                    copyButton.textContent = hqT('copy_link');
                }, 2000);
            });
        };
        
        const phoneButton = document.createElement('button');
        phoneButton.textContent = hqT('call_hq');
        phoneButton.style.cssText = `
            background: #28a745; color: white; border: none; padding: 8px 16px;
            border-radius: 6px; cursor: pointer; margin: 10px 5px; font-size: 0.9rem;
        `;
        phoneButton.onclick = function() {
            window.open('tel:+14155091210', '_self');
        };
        
        callInstructions.appendChild(document.createElement('br'));
        callInstructions.appendChild(copyButton);
        callInstructions.appendChild(phoneButton);
    });
    
    jitsiApi.addEventListener('participantJoined', function(participant) {
        callStatus.textContent = hqT('joined');
        callInstructions.innerHTML = '<strong>' + hqT('in_progress') + '</strong>';
    });
    
    jitsiApi.addEventListener('participantLeft', function(participant) {
        callStatus.textContent = hqT('left');
    });
    
    jitsiApi.addEventListener('videoConferenceLeft', function() {
        endCall();
    });
    
    jitsiApi.addEventListener('readyToClose', function() {
        endCall();
    });
}

function endCall() {
    if (jitsiApi) {
        jitsiApi.dispose();
        jitsiApi = null;
    }
    
    // Hide the modal
    document.getElementById('callModal').style.display = 'none';
    
    // Reset the UI
    document.getElementById('jitsiContainer').style.display = 'none';
    document.getElementById('jitsi-meet').innerHTML = '';
    
    // Reset status
    document.getElementById('callTitle').textContent = hqT('connecting');
    document.getElementById('callStatus').textContent = hqT('initializing');
    document.getElementById('callInstructions').textContent = hqT('room_setup');
    
    currentCallType = null;
}

// Close modal when clicking outside
window.onclick = function(event) {
    const modal = document.getElementById('callModal');
    if (event.target === modal) {
        endCall();
    }
}

// Handle browser navigation/close
window.addEventListener('beforeunload', function() {
    if (jitsiApi) {
        jitsiApi.dispose();
    }
});

// Utility functions
function copyToClipboard(text) {
    if (navigator.clipboard) {
        navigator.clipboard.writeText(text).then(() => {
            console.log('Link copied to clipboard');
            // Visual feedback
            event.target.textContent = hqT('copied');
            setTimeout(() => {
                event.target.textContent = hqT('copy_link');
            }, 2000);
        }).catch(err => {
            console.error('Failed to copy:', err);
            fallbackCopyTextToClipboard(text);
        });
    } else {
        fallbackCopyTextToClipboard(text);
    }
}

function fallbackCopyTextToClipboard(text) {
    const textArea = document.createElement("textarea");
    textArea.value = text;
    document.body.appendChild(textArea);
    textArea.focus();
    textArea.select();
    try {
        const successful = document.execCommand('copy');
        if (successful) {
            event.target.textContent = hqT('copied');
            setTimeout(() => {
                event.target.textContent = hqT('copy_link');
            }, 2000);
        }
    } catch (err) {
        console.error('Fallback: Oops, unable to copy', err);
        alert(hqT('copy_failed') + ' ' + text);
    }
    document.body.removeChild(textArea);
}

function openWhatsApp() {
    const phone = '+14155091210';
    const message = encodeURIComponent(hqT('whatsapp'));
    const whatsappUrl = `https://wa.me/${phone}?text=${message}`;
    window.open(whatsappUrl, '_blank');
}

function openFaceTime() {
    // FaceTime URL scheme (works on iOS/macOS)
    const phone = '+14155091210';
    const facetimeUrl = `facetime://${phone}`;
    
    try {
        window.location.href = facetimeUrl;
    } catch (error) {
        console.log('FaceTime not available, falling back to regular call');
        window.open(`tel:${phone}`, '_self');
    }
}

// Test function for debugging
function testFunction() {
    console.log('Test function called!');
    alert(hqT('debug_test'));
    
    console.log('Available functions:');
    console.log('- startVideoCall:', typeof startVideoCall);
    console.log('- startVoiceCall:', typeof startVoiceCall);
    console.log('- showSimpleCallInterface:', typeof showSimpleCallInterface);
    console.log('- loadJitsiAPI:', typeof loadJitsiAPI);
    
    console.log('Button elements:');
    console.log('- videoCallBtn:', document.getElementById('videoCallBtn'));
    console.log('- voiceCallBtn:', document.getElementById('voiceCallBtn'));
    
    console.log('Modal element:');
    console.log('- callModal:', document.getElementById('callModal'));
}

// Add some debugging
console.log('Call headquarters script loaded');
console.log('Current protocol:', window.location.protocol);
console.log('Secure context:', window.isSecureContext);
</script>

<?php require_once 'includes/footer.php'; ?> 