<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>AI Chatbot</title>

    <link rel="stylesheet" href="/assets/style.css">
</head>

<body>

<div class="chat-wrapper">

    <div class="chat-header">
        <div>
            <h2>AI Assistant</h2>
            <span>Online</span>
        </div>
    </div>

    <div id="chat-messages" class="chat-messages">

        <div class="message bot-message">
            Hello! How can I help you today?
        </div>

    </div>

    <div class="chat-input-area">

        <input
            type="text"
            id="message-input"
            placeholder="Type your message..."
            autocomplete="off"
        >

        <button id="send-button">
            Send
        </button>

    </div>

</div>

<script src="/assets/chat.js"></script>

</body>
</html>