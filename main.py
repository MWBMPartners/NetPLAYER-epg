#Processing of Metadata

#https://chat.openai.com/share/c43d77ed-aed3-419e-9d57-92bca4a6e29f

import argparse #Import argparse to parse agurments from external sources
import sys #Initialise the Systme library, used for basic Python functions, including handling of arguments
import os #import OS library dependency
import importlib.util
import re #import regular expressions library dependency
import subprocess #import Python subprocess library which is required to run another Python script within this one
import time #Import Time library, to allow us to use time functions and record date and time
import socket #Import network socket libraries - https://docs.python.org/3/library/socket.html#socket-objects
import requests #Import the Request module, to allow the script to carry out network request tasks
import json #Allow the script ot work with JSON #test

def importComponents(directory):
    components = {}
    for filename in os.listdir(directory):
        if filename.endswith(".py") and filename != "__init__.py":
            module_name = os.path.splitext(filename)[0]
            module_path = os.path.join(directory, filename)
            spec = importlib.util.spec_from_file_location(module_name, module_path)
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            components[module_name] = module
    return components

def processMetadata(netplayerid=None, provider=None, providerchannelid=None, components=None):
    print("NetPLAYER Channel ID: ", netplayerid)
    print("Provider: ", provider)
    print("Provider Channel ID: ", providerchannelid)

    if provider is not None and providerchannelid is not None:
        if (provider == "BauerRadio"):
            urlInfoShows = components["BauerRadio"].getInfoShowsURL(providerchannelid)
            print("Shows Info URL (data source):" + urlInfoShows)
        else:
            print("ERROR: Processing not yet implemented for provider: " + provider)
    elif netplayerid is not None:
        print("ERROR: Processing not yet NetPLAYER Channel IDs")

        

def main(components=None):
    parser = argparse.ArgumentParser(
        description="pyEPG - download and process TV and radio programme guide (EPG) data from UK providers.",
        formatter_class=argparse.RawDescriptionHelpFormatter,
        epilog="""Providers:
  BauerRadio      Bauer Media radio (Kiss, Hits Radio, ...). Channel ID is the Bauer station code, e.g. ki1
  UK_Freely, UK_Sky, UK_ITV, RadioPlayer, UK_GlobalRadio
                  Groundwork/notes only - not yet available from the command line

Example:
  python main.py --provider BauerRadio --providerchannelid ki1

More help: README.md""")
    parser.add_argument("--netplayerid", help="The Unique NetPLAYER Channel ID for the channel data to process", default=None)
    parser.add_argument("--provider", help="The name of the provider from which you'd like to obtain the data", default=None)
    parser.add_argument("--providerchannelid", help="The Unique ID this channel is referred to by the Provider", default=None)
    args = parser.parse_args()
    processMetadata(args.netplayerid, args.provider, args.providerchannelid, components)

if __name__ == "__main__":
    sharedComponents = importComponents(os.path.join(os.path.dirname(os.path.abspath(__file__)), "providers"))

    # Now you can access the components by their module names
    for name, component in sharedComponents.items():
        print(f"Loaded component: {name}")
    
    main(sharedComponents)

