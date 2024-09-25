#Processing of Bauer Media (UK) Meta Data

#https://chat.openai.com/share/c43d77ed-aed3-419e-9d57-92bca4a6e29f

import argparse #Import argparse to parse agurments from external sources
import sys #Initialise the Systme library, used for basic Python functions, including handling of arguments
import os #import OS library dependency
import re #import regular expressions library dependency
import subprocess #import Python subprocess library which is required to run another Python script within this one
import time #Import Time library, to allow us to use time functions and record date and time
import socket #Import network socket libraries - https://docs.python.org/3/library/socket.html#socket-objects
import mysql.connector #Import MySQL/MariaDB connectivity
import requests #Import the Request module, to allow the script to carry out network request tasks
import json #Allow the script ot work with JSON

#All URLs below must be URL encoded when used
#    GENERIC
#        https://listenapi.planetradio.co.uk/api9.2/initweb/hit
#        https://listenapi.planetradio.co.uk/api9.2/stations/GB?premium=1
#        https://listenapi.planetradio.co.uk/api9.2/stations_nowplaying/GB?premium=1
#        https://listenapi.planetradio.co.uk/api9.2/stations_nowplaying/GB?StationCode%5B%5D=hrl&premium=1

#    Kiss FM Recently played
#        https://listenapi.planetradio.co.uk/api9.2/events/ki1/2024-05-15%2012:56:30/100
#        https://listenapi.planetradio.co.uk/api9.2/initweb/ki1

#    Hits Radio
#        London
#            https://listenapi.planetradio.co.uk/api9.2/stations_nowplaying/GB?StationCode%5B%5D=hrl&premium=1

#    Bauer Podcasts
#        https://listenapi.planetradio.co.uk/api9.2/podcastchannelsregion/GB



def getInfoShowsURL(BauerCode=None, userPremium: bool=False):
    if BauerCode is not None:
        if userPremium is False:
            urlInfoShows = "https://listenapi.planetradio.co.uk/api9.2/shows?BrandCode=" + BauerCode + "&premium=1&premium_user=1"
        else:
            urlInfoShows = "https://listenapi.planetradio.co.uk/api9.2/shows?BrandCode=" + BauerCode + "&premium=0&premium_user=0"
    else:
        urlInfoShows = None
            
    return urlInfoShows

def getPodcastMetaURL(CountryCode="GB", userPremium: bool=False):
    if BauerCode is not None:
        urlPodcastMeta = "https://listenapi.planetradio.co.uk/api9.2/podcastchannelsregion/" + BauerCode
    else:
        urlPodcastMeta = None
            
    return urlPodcastMeta

def getInfoNowPlayingURL(StationCode=None, CountryCode="GB", userPremium: bool=False):
    if StationCode is not None:
        if CountryCode is not None:
            if userPremium is True:
                urlInfoNowPlaying = "https://listenapi.planetradio.co.uk/api9.2/stations_nowplaying/" + CountryCode + "?StationCode%5B%5D=" + StationCode + "&premium=1&premium_user=1"
            else:
                urlInfoNowPlaying = "https://listenapi.planetradio.co.uk/api9.2/stations_nowplaying/" + CountryCode + "?StationCode%5B%5D=" + StationCode + "&premium=0&premium_user=0"
        else:
            if userPremium is True:
                urlInfoNowPlaying = "https://listenapi.planetradio.co.uk/api9.2/stations_nowplaying/?StationCode%5B%5D=" + StationCode + "&premium=1&premium_user=1"
            else:
                urlInfoNowPlaying = "https://listenapi.planetradio.co.uk/api9.2/stations_nowplaying/?StationCode%5B%5D=" + StationCode + "&premium=0&premium_user=0"
    else:
        if CountryCode is not None:
            if userPremium is True:
                urlInfoNowPlaying = "https://listenapi.planetradio.co.uk/api9.2/stations_nowplaying/" + CountryCode + "?premium=1&premium_user=1"
            else:
                urlInfoNowPlaying = "https://listenapi.planetradio.co.uk/api9.2/stations_nowplaying/" + CountryCode + "?premium=0&premium_user=0"
        else:
            if userPremium is True:
                urlInfoNowPlaying = "https://listenapi.planetradio.co.uk/api9.2/stations_nowplaying/?premium=1&premium_user=1"
            else:
                urlInfoNowPlaying = "https://listenapi.planetradio.co.uk/api9.2/stations_nowplaying/?premium=0&premium_user=0"

    return urlInfoNowPlaying

def function2():
    return "This is function 2 from component 1"
