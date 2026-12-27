<?php

// Phase 7.3 NVR excerpts. Synthetic titles, no identifying data from the installation.
return [
    'class' => "class=NVR\r\n",
    'model' => "type=DHI-NVR4232-4KS2/L\r\n",
    'firmware' => "version=4.003.0000000.1.R,build:2024-05-15\r\n",
    'cgi' => "version=2.84\r\n",
    'inputs' => "result=0\r\n",
    'maximum' => "table.MaxRemoteInputChannels=32\r\n",
    'states' => ['states' => [
        ['channel' => 6, 'connectionState' => 'Connected'],
        ['channel' => 8, 'connectionState' => 'Unconnect'],
        ['channel' => 12, 'connectionState' => 'Connected'],
        ['channel' => 16, 'connectionState' => 'Empty'],
    ]],
    'titles' => "table.ChannelTitle[6].Name=Вход|№ 1\r\ntable.ChannelTitle[12].Name=Въезд\r\ntable.ChannelTitle[16].Name=Канал 17\r\n",
    'events' => "events[1]=CrossLineDetection\r\nevents[2]=CrossRegionDetection\r\nevents[17]=SmartMotionHuman\r\nevents[18]=SmartMotionVehicle\r\n",
    'rules' => '',
];
